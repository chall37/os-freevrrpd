#!/usr/local/bin/php
<?php

/*
 * FreeVRRPd Interface Sync Script
 *
 * Synchronizes interface assignments with VRID state.
 * Called after freevrrpd starts to ensure ngeth interfaces
 * are registered as first-class OPNsense interfaces.
 *
 * This script does NOT create firewall rules (that's the wizard's job
 * or user's responsibility for manual VRID creation).
 *
 * Usage: sync_interfaces.php [--verbose]
 */

require_once('config.inc');
require_once('util.inc');
require_once('plugins.inc.d/freevrrpd.inc');

$verbose = in_array('--verbose', $argv);

function freevrrpd_log($msg, $level = LOG_INFO) {
    global $verbose;
    if ($verbose || $level >= LOG_WARNING) {
        echo $msg . "\n";
    }
    syslog($level, "freevrrpd_sync: " . $msg);
}

/**
 * Get all ngeth interfaces currently on the system with their IP addresses
 * @return array [ifname => [ips => [ip1, ip2], mac => mac]]
 */
function get_ngeth_interfaces() {
    $interfaces = [];
    $output = [];
    exec('/sbin/ifconfig -l', $output);

    if (empty($output[0])) {
        return $interfaces;
    }

    foreach (explode(' ', $output[0]) as $ifname) {
        if (!preg_match('/^ngeth(\d+)$/', $ifname)) {
            continue;
        }

        $ifconfig = [];
        exec("/sbin/ifconfig {$ifname} 2>/dev/null", $ifconfig);
        $ifconfig_str = implode("\n", $ifconfig);

        // Extract IPv4 addresses
        $ips = [];
        preg_match_all('/inet\s+(\d+\.\d+\.\d+\.\d+)/', $ifconfig_str, $matches);
        if (!empty($matches[1])) {
            $ips = $matches[1];
        }

        // Extract MAC
        $mac = '';
        if (preg_match('/ether\s+([0-9a-f:]+)/i', $ifconfig_str, $m)) {
            $mac = $m[1];
        }

        $interfaces[$ifname] = [
            'ips' => $ips,
            'mac' => $mac
        ];
    }

    return $interfaces;
}

/**
 * Get all VRIDs from config
 * @return array [uuid => [enabled, serverid, addresses, interface]]
 */
function get_vrids() {
    $vrids = [];

    $model = new \OPNsense\Freevrrpd\Freevrrpd();
    foreach ($model->vrids->vrid->iterateItems() as $uuid => $vrid) {
        $addresses = (string)$vrid->addresses;
        // Extract just IP addresses without netmask
        $vips = [];
        foreach (explode(',', $addresses) as $addr) {
            $addr = trim($addr);
            if (!empty($addr)) {
                $vips[] = explode('/', $addr)[0];
            }
        }

        $vrids[$uuid] = [
            'enabled' => (string)$vrid->enabled === '1',
            'serverid' => (string)$vrid->serverid,
            'interface' => (string)$vrid->interface,
            'vips' => $vips
        ];
    }

    return $vrids;
}

/**
 * Find ngeth interface for a VRID by matching VIP addresses
 * @param array $vrid VRID config
 * @param array $ngeth_interfaces ngeth interface list
 * @return string|null ngeth interface name or null
 */
function find_ngeth_for_vrid($vrid, $ngeth_interfaces) {
    foreach ($ngeth_interfaces as $ifname => $info) {
        foreach ($vrid['vips'] as $vip) {
            if (in_array($vip, $info['ips'])) {
                return $ifname;
            }
        }
    }
    return null;
}

/**
 * Get existing interface assignments
 * @return array [ifkey => [if => device, descr => descr, enabled => bool]]
 */
function get_interface_assignments() {
    global $config;
    $assignments = [];

    if (!isset($config['interfaces'])) {
        return $assignments;
    }

    foreach ($config['interfaces'] as $key => $iface) {
        if (!is_array($iface) || empty($iface['if'])) {
            continue;
        }
        // Only track proper vrrpN assignments (not auto-created ngethN entries)
        if (preg_match('/^vrrp\d+$/', $key) && preg_match('/^ngeth/', $iface['if'])) {
            $assignments[$key] = [
                'if' => $iface['if'],
                'descr' => $iface['descr'] ?? '',
                'enabled' => !isset($iface['enable']) || $iface['enable'] === '1'
            ];
        }
    }

    return $assignments;
}

/**
 * Create or update interface assignment
 * @param string $device ngeth device name
 * @param string $descr interface description
 * @param bool $enabled whether to enable the interface
 * @return string|null interface key on success
 */
function ensure_interface_assignment($device, $descr, $enabled = true) {
    global $config;

    // Check if a proper vrrpN assignment already exists for this device
    if (isset($config['interfaces'])) {
        foreach ($config['interfaces'] as $key => &$iface) {
            if (!is_array($iface)) {
                continue;
            }
            // Only match vrrpN style keys (not auto-created ngethN keys)
            if (preg_match('/^vrrp\d+$/', $key) && isset($iface['if']) && $iface['if'] === $device) {
                // Update enabled state if needed
                if ($enabled && (!isset($iface['enable']) || $iface['enable'] !== '1')) {
                    // Don't auto-enable if user disabled - just warn
                    freevrrpd_log("Interface {$key} ({$device}) is disabled but VRID is enabled", LOG_WARNING);
                } elseif (!$enabled) {
                    $iface['enable'] = '0';
                }
                return $key;
            }
        }
        unset($iface);
    }

    // Create new assignment
    if (!isset($config['interfaces'])) {
        $config['interfaces'] = [];
    }

    // Find next available vrrpN key
    $num = 1;
    while (isset($config['interfaces']["vrrp{$num}"])) {
        $num++;
    }
    $key = "vrrp{$num}";

    $config['interfaces'][$key] = [
        'if' => $device,
        'descr' => $descr,
        'enable' => $enabled ? '1' : '0',
        'ipaddr' => '',  // IP managed by freevrrpd
        'subnet' => '',
        'type' => 'none'
    ];

    freevrrpd_log("Created interface assignment {$key} for {$device}");
    return $key;
}

/**
 * Disable an interface assignment
 * @param string $key interface key
 */
function disable_interface_assignment($key) {
    global $config;

    if (isset($config['interfaces'][$key])) {
        if (!isset($config['interfaces'][$key]['enable']) ||
            $config['interfaces'][$key]['enable'] === '1') {
            $config['interfaces'][$key]['enable'] = '0';
            freevrrpd_log("Disabled interface assignment {$key}");
        }
    }
}

// Main execution
freevrrpd_log("Starting interface sync", LOG_INFO);

// Load config
$config = parse_config();
$config_changed = false;

// Get VRIDs first to know what we're looking for
$vrids = get_vrids();
$enabled_vrids = array_filter($vrids, function($v) { return $v['enabled']; });

freevrrpd_log("Found " . count($vrids) . " VRIDs configured (" . count($enabled_vrids) . " enabled)", LOG_INFO);

// Wait for ngeth interfaces to get IPs (freevrrpd needs time to configure them)
$max_wait = 10;  // seconds
$wait_interval = 1;
$ngeth_interfaces = [];

if (count($enabled_vrids) > 0) {
    for ($waited = 0; $waited < $max_wait; $waited += $wait_interval) {
        $ngeth_interfaces = get_ngeth_interfaces();

        // Check if we have ngeth interfaces with IPs
        $ngeth_with_ips = array_filter($ngeth_interfaces, function($info) {
            return !empty($info['ips']);
        });

        if (count($ngeth_with_ips) >= count($enabled_vrids)) {
            freevrrpd_log("Found " . count($ngeth_with_ips) . " ngeth interfaces with IPs after {$waited}s", LOG_INFO);
            break;
        }

        if ($waited == 0) {
            freevrrpd_log("Waiting for ngeth interfaces to get IPs...", LOG_INFO);
        }
        sleep($wait_interval);
    }

    if (count($ngeth_interfaces) == 0) {
        freevrrpd_log("No ngeth interfaces found after {$max_wait}s wait", LOG_WARNING);
    }
} else {
    $ngeth_interfaces = get_ngeth_interfaces();
}

$assignments = get_interface_assignments();

freevrrpd_log("Found " . count($ngeth_interfaces) . " ngeth interfaces", LOG_INFO);
freevrrpd_log("Found " . count($assignments) . " existing VRRP assignments", LOG_INFO);

// Track which ngeth interfaces we've matched
$matched_ngeth = [];

// Process each VRID
foreach ($vrids as $uuid => $vrid) {
    $serverid = $vrid['serverid'];
    $descr = "VRRP{$serverid}";

    if ($vrid['enabled']) {
        // Find ngeth interface for this VRID
        $ngeth = find_ngeth_for_vrid($vrid, $ngeth_interfaces);

        if ($ngeth === null) {
            // ngeth not found - freevrrpd may not have created it yet
            freevrrpd_log("No ngeth interface found for VRID {$serverid} (VIPs: " .
                    implode(', ', $vrid['vips']) . ")", LOG_WARNING);
            continue;
        }

        $matched_ngeth[$ngeth] = $serverid;
        freevrrpd_log("VRID {$serverid} matched to {$ngeth}", LOG_INFO);

        // Ensure interface assignment exists
        $old_assignments = get_interface_assignments();
        $key = ensure_interface_assignment($ngeth, $descr, true);
        $new_assignments = get_interface_assignments();

        if ($old_assignments !== $new_assignments) {
            $config_changed = true;
        }

    } else {
        // VRID disabled - find and disable any matching assignment
        $ngeth = find_ngeth_for_vrid($vrid, $ngeth_interfaces);
        if ($ngeth !== null) {
            foreach ($assignments as $key => $assign) {
                if ($assign['if'] === $ngeth && $assign['enabled']) {
                    disable_interface_assignment($key);
                    $config_changed = true;
                }
            }
        }
    }
}

// Clean up orphaned assignments (vrrpN assignments for non-existent ngeth devices)
foreach ($assignments as $key => $assign) {
    $device = $assign['if'];
    if (preg_match('/^ngeth/', $device)) {
        // Check if this ngeth was matched to a VRID
        if (!isset($matched_ngeth[$device])) {
            // Check if ngeth device exists
            if (isset($ngeth_interfaces[$device])) {
                freevrrpd_log("Interface assignment {$key} ({$device}) has no matching VRID", LOG_WARNING);
            } else {
                // ngeth doesn't exist - VRID was deleted, clean up assignment
                freevrrpd_log("Removing orphaned interface assignment {$key} (device {$device} no longer exists)");
                unset($config['interfaces'][$key]);
                $config_changed = true;
            }
        }
    }
}

// Save config if changed
if ($config_changed) {
    write_config("FreeVRRPd interface sync");
    freevrrpd_log("Configuration saved", LOG_INFO);
} else {
    freevrrpd_log("No configuration changes needed", LOG_INFO);
}

freevrrpd_log("Interface sync complete", LOG_INFO);
