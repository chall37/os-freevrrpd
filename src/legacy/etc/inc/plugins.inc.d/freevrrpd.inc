<?php

/*
 * Copyright (C) 2024 Deciso B.V.
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without
 * modification, are permitted provided that the following conditions are met:
 *
 * 1. Redistributions of source code must retain the above copyright notice,
 *    this list of conditions and the following disclaimer.
 *
 * 2. Redistributions in binary form must reproduce the above copyright
 *    notice, this list of conditions and the following disclaimer in the
 *    documentation and/or other materials provided with the distribution.
 *
 * THIS SOFTWARE IS PROVIDED ``AS IS'' AND ANY EXPRESS OR IMPLIED WARRANTIES,
 * INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY
 * AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE
 * AUTHOR BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY,
 * OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF
 * SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS
 * INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN
 * CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
 * ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
 * POSSIBILITY OF SUCH DAMAGE.
 */

/**
 * Register freevrrpd device types with OPNsense
 * Called during boot and configuration changes
 * @return array device definitions
 */
function freevrrpd_devices()
{
    $devices = [];

    // Get active ngeth interfaces from system
    $ngeth_interfaces = [];
    $output = [];
    exec('/sbin/ifconfig -l', $output);
    if (!empty($output[0])) {
        foreach (explode(' ', $output[0]) as $ifname) {
            if (preg_match('/^ngeth(\d+)$/', $ifname, $matches)) {
                $ifnum = $matches[1];
                $ngeth_interfaces[$ifname] = [
                    'descr' => "VRRP Interface ({$ifname})",
                    'ifdescr' => "VRRP{$ifnum}",
                    'name' => $ifname
                ];
            }
        }
    }

    $devices[] = [
        'function' => 'freevrrpd_configure_device',
        'names' => $ngeth_interfaces,
        'pattern' => '^ngeth',
        'volatile' => true,
        'type' => 'vrrp',
    ];

    return $devices;
}

/**
 * Register freevrrpd interfaces for assignment
 * Makes ngeth interfaces available in Interfaces -> Assignments
 * @return array interface definitions
 */
function freevrrpd_interfaces()
{
    $interfaces = [];

    // Get all ngeth interfaces currently on the system
    $output = [];
    exec('/sbin/ifconfig -l', $output);
    if (!empty($output[0])) {
        foreach (explode(' ', $output[0]) as $ifname) {
            if (preg_match('/^ngeth(\d+)$/', $ifname, $matches)) {
                $ifnum = $matches[1];
                // Default short name
                $descr = "VRRP{$ifnum}";

                // Try to match to a VRID to get the server ID
                $model = new \OPNsense\Freevrrpd\Freevrrpd();
                foreach ($model->vrids->vrid->iterateItems() as $uuid => $vrid) {
                    if ((string)$vrid->enabled == '1') {
                        $serverid = (string)$vrid->serverid;
                        $addresses = (string)$vrid->addresses;
                        // Match by checking if this ngeth has the VIP address
                        $ifconfig_output = [];
                        exec("/sbin/ifconfig {$ifname} 2>/dev/null", $ifconfig_output);
                        $ifconfig_str = implode("\n", $ifconfig_output);
                        $vip = explode('/', $addresses)[0];
                        if (strpos($ifconfig_str, $vip) !== false) {
                            $descr = "VRRP{$serverid}";
                            break;
                        }
                    }
                }

                $interfaces[$ifname] = [
                    'enable' => true,
                    'if' => $ifname,
                    'descr' => $descr,
                    'type' => 'none',
                    'virtual' => true,
                    'networks' => []
                ];
            }
        }
    }

    return $interfaces;
}

/**
 * Configure freevrrpd device (called when device is assigned)
 * @param string $device device name
 * @return array empty or error messages
 */
function freevrrpd_configure_device($device)
{
    // ngeth devices are managed by freevrrpd itself
    // Nothing to configure here - just acknowledge the device
    return [];
}

/**
 * Find or create an interface assignment for a device
 * OPNsense firewall rules need interface assignment keys, not device names
 * @param object $configObj config object
 * @param string $device device name (e.g., 'ngeth0')
 * @param string $descr description for the interface
 * @return string|null assignment key (e.g., 'vrrp1') or null on failure
 */
function freevrrpd_get_or_create_interface_assignment($configObj, $device, $descr)
{
    // Check if already assigned
    if (isset($configObj->interfaces)) {
        foreach ($configObj->interfaces->children() as $key => $iface) {
            if ((string)$iface->if === $device) {
                return $key;
            }
        }
    }

    // Find next available vrrpN key
    $num = 1;
    while (isset($configObj->interfaces->{"vrrp{$num}"})) {
        $num++;
    }
    $key = "vrrp{$num}";

    // Create interface assignment
    $iface = $configObj->interfaces->addChild($key);
    $iface->addChild('if', $device);
    $iface->addChild('descr', $descr);
    $iface->addChild('enable', '1');
    $iface->addChild('ipaddr', '');  // IP managed by freevrrpd, not OPNsense

    return $key;
}

/**
 * Create visible firewall rules for a VRRP interface (legacy/top-level rules)
 * Called when VRID is created/enabled
 * @param string $device device name (e.g., 'ngeth0')
 * @param string $vridServerid VRID server ID for description
 * @return bool success
 */
function freevrrpd_create_firewall_rules($device, $vridServerid)
{
    $config = \OPNsense\Core\Config::getInstance();
    $configObj = $config->object();

    // Get or create interface assignment for this device
    $descr = "VRRP{$vridServerid}";
    $ifkey = freevrrpd_get_or_create_interface_assignment($configObj, $device, $descr);
    if ($ifkey === null) {
        return false;
    }

    // Ensure filter section exists
    if (!isset($configObj->filter)) {
        $configObj->addChild('filter');
    }

    // Check if rules already exist for this interface
    if (isset($configObj->filter->rule)) {
        foreach ($configObj->filter->rule as $rule) {
            if ((string)$rule->interface === $ifkey &&
                strpos((string)$rule->descr, 'VRRP') !== false) {
                // Rules already exist
                $config->save();  // Save interface assignment if new
                return true;
            }
        }
    }

    // Create IPv4 pass rule (like LAN's default rule)
    $rule4 = $configObj->filter->addChild('rule');
    $rule4->addChild('type', 'pass');
    $rule4->addChild('ipprotocol', 'inet');
    $rule4->addChild('descr', "Default allow VRRP{$vridServerid} to any rule");
    $rule4->addChild('interface', $ifkey);
    $source4 = $rule4->addChild('source');
    $source4->addChild('network', $ifkey);
    $dest4 = $rule4->addChild('destination');
    $dest4->addChild('any');

    // Create IPv6 pass rule
    $rule6 = $configObj->filter->addChild('rule');
    $rule6->addChild('type', 'pass');
    $rule6->addChild('ipprotocol', 'inet6');
    $rule6->addChild('descr', "Default allow VRRP{$vridServerid} IPv6 to any rule");
    $rule6->addChild('interface', $ifkey);
    $source6 = $rule6->addChild('source');
    $source6->addChild('network', $ifkey);
    $dest6 = $rule6->addChild('destination');
    $dest6->addChild('any');

    $config->save();
    return true;
}

/**
 * Query the actual ngeth interface name for a VRID.
 * freevrrpd names its netgraph node "freevrrpd_vrid{N}" but the ngeth interface
 * is numbered sequentially (ngeth0, ngeth1...) regardless of VRID.
 *
 * @param int $vrid The VRID number
 * @return string|null The ngeth interface name (e.g., 'ngeth0') or null if not found
 */
function freevrrpd_get_ngeth_for_vrid($vrid)
{
    $output = [];
    // The netgraph node is named freevrrpd_vrid{N}
    exec("/usr/sbin/ngctl msg freevrrpd_vrid{$vrid}: getifname 2>/dev/null", $output);
    // Parse output: 'Rec'd response "getifname" (1) from "[24]:":'
    //               'Args:   "ngeth0"'
    foreach ($output as $line) {
        if (preg_match('/Args:\s*"(ngeth\d+)"/', $line, $matches)) {
            return $matches[1];
        }
    }
    return null;
}

/**
 * Create firewall rules and interface assignment for VRRP (wizard version).
 * Uses wizardToken for identification and pre-allocated ifkey.
 * IMPORTANT: Does NOT save config - caller must call Config::save() after all mutations.
 *
 * @param int $vridServerid The VRID number
 * @param string $wizardToken Unique token for rule identification
 * @param string $ifkey Pre-allocated interface key (e.g., 'vrrp1')
 * @param string $ngethDevice The actual ngeth device name (e.g., 'ngeth0') - discovered via freevrrpd_get_ngeth_for_vrid()
 * @return array ['success' => bool, 'ifkey' => string, 'rulesCreated' => int]
 */
function freevrrpd_create_firewall_rules_with_token($vridServerid, $wizardToken, $ifkey, $ngethDevice)
{
    $config = \OPNsense\Core\Config::getInstance();
    $configObj = $config->object();

    // NOTE: Interface assignment is created separately by the wizard's createInterfaceAssignment()
    // This function only creates firewall rules. The $ngethDevice parameter is included for
    // completeness but the rules reference $ifkey (the assignment key) not the device name.

    // Ensure filter section exists
    if (!isset($configObj->filter)) {
        $configObj->addChild('filter');
    }

    // IMPORTANT: Every rule created MUST include [{$wizardToken}] in description
    // This is how we identify and delete our rules later

    // Create IPv4 pass rule
    $rule4 = $configObj->filter->addChild('rule');
    $rule4->addChild('type', 'pass');
    $rule4->addChild('ipprotocol', 'inet');
    $rule4->addChild('descr', "VRRP{$vridServerid} allow LAN [{$wizardToken}]");
    $rule4->addChild('interface', $ifkey);
    $source4 = $rule4->addChild('source');
    $source4->addChild('network', $ifkey);
    $dest4 = $rule4->addChild('destination');
    $dest4->addChild('any');

    // Create IPv6 pass rule
    $rule6 = $configObj->filter->addChild('rule');
    $rule6->addChild('type', 'pass');
    $rule6->addChild('ipprotocol', 'inet6');
    $rule6->addChild('descr', "VRRP{$vridServerid} allow LAN IPv6 [{$wizardToken}]");
    $rule6->addChild('interface', $ifkey);
    $source6 = $rule6->addChild('source');
    $source6->addChild('network', $ifkey);
    $dest6 = $rule6->addChild('destination');
    $dest6->addChild('any');

    // DO NOT save here - caller (commitConfigChanges) performs single save
    // This preserves the "single save" invariant

    return [
        'success' => true,
        'ifkey' => $ifkey,
        'rulesCreated' => 2
    ];
}

/**
 * Delete firewall rules by wizardToken.
 * IMPORTANT: Does NOT save config - caller must call Config::save() after all mutations.
 *
 * @param string $wizardToken Unique token embedded in rule descriptions
 * @return array ['success' => bool, 'deletedCount' => int, 'error' => string|null]
 */
function freevrrpd_delete_firewall_rules_by_token($wizardToken)
{
    // Guard: prevent accidentally deleting all rules if token is empty
    if (empty($wizardToken)) {
        return [
            'success' => false,
            'deletedCount' => 0,
            'error' => 'wizardToken is empty - refusing to delete'
        ];
    }

    $config = \OPNsense\Core\Config::getInstance();
    $configObj = $config->object();

    // Guard: filter section or rules may not exist
    if (!isset($configObj->filter) || !isset($configObj->filter->rule)) {
        return [
            'success' => true,
            'deletedCount' => 0,
            'note' => 'No firewall rules exist'
        ];
    }

    $toDelete = [];

    // Scan all rules, match by exact bracketed token in description
    $index = 0;
    foreach ($configObj->filter->rule as $rule) {
        $descr = (string)$rule->descr;

        // Match: description contains our unique wizard token in brackets
        if (strpos($descr, "[{$wizardToken}]") !== false) {
            $toDelete[] = $index;
        }
        $index++;
    }

    // Delete in reverse order to preserve indices during deletion
    rsort($toDelete);
    foreach ($toDelete as $idx) {
        unset($configObj->filter->rule[$idx]);
    }

    // DO NOT save here - caller (rollbackConfigCommitted) performs single save
    // This preserves the "single save" invariant

    return [
        'success' => true,
        'deletedCount' => count($toDelete)
    ];
}

/**
 * Delete firewall rules and interface assignment for a VRRP device
 * @param string $device device name (e.g., 'ngeth0')
 * @return bool success
 */
function freevrrpd_delete_firewall_rules($device)
{
    $config = \OPNsense\Core\Config::getInstance();
    $configObj = $config->object();

    // Find the interface assignment key for this device
    $ifkey = null;
    if (isset($configObj->interfaces)) {
        foreach ($configObj->interfaces->children() as $key => $iface) {
            if ((string)$iface->if === $device) {
                $ifkey = $key;
                break;
            }
        }
    }

    // If no assignment found, nothing to delete
    if ($ifkey === null) {
        return true;
    }

    // Delete firewall rules for this interface
    if (isset($configObj->filter) && isset($configObj->filter->rule)) {
        $toRemove = [];
        $index = 0;
        foreach ($configObj->filter->rule as $rule) {
            if ((string)$rule->interface === $ifkey &&
                strpos((string)$rule->descr, 'VRRP') !== false) {
                $toRemove[] = $index;
            }
            $index++;
        }

        // Remove in reverse order to preserve indices
        rsort($toRemove);
        foreach ($toRemove as $idx) {
            unset($configObj->filter->rule[$idx]);
        }
    }

    // Delete the interface assignment
    unset($configObj->interfaces->$ifkey);

    $config->save();
    return true;
}

/**
 * Called when interfaces are being configured
 * @return array of commands to execute
 */
function freevrrpd_configure()
{
    return ['freevrrpd_configure_do'];
}

/**
 * Actual configuration function
 */
function freevrrpd_configure_do($verbose = false)
{
    // Trigger service reconfiguration if needed
    $model = new \OPNsense\Freevrrpd\Freevrrpd();
    if ((string)$model->general->enabled == '1') {
        if ($verbose) {
            echo "freevrrpd: reconfiguring service\n";
        }
        // Service management is handled by configd
    }
    return;
}

/**
 * Syslog configuration
 * @return array syslog facilities
 */
function freevrrpd_syslog()
{
    return [
        'freevrrpd' => ['facility' => ['freevrrpd']]
    ];
}

/**
 * Service definition for status/control
 * @return array service definition
 */
function freevrrpd_services()
{
    $services = [];
    $model = new \OPNsense\Freevrrpd\Freevrrpd();

    if ((string)$model->general->enabled == '1') {
        $services[] = [
            'name' => 'freevrrpd',
            'description' => 'FreeVRRPd VRRP Daemon',
            'configd' => [
                'start' => ['freevrrpd start'],
                'stop' => ['freevrrpd stop'],
                'restart' => ['freevrrpd restart'],
            ],
            'pidfile' => '/var/run/freevrrpd.pid'
        ];
    }

    return $services;
}
