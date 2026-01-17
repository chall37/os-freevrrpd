<?php

/*
 * Copyright (C) 2024 Chris Hall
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
 * Register freevrrpd service
 */
function freevrrpd_services()
{
    $services = [];

    if (freevrrpd_enabled()) {
        $services[] = [
            'description' => gettext('FreeVRRPd VRRP Daemon'),
            'configd' => [
                'restart' => ['freevrrpd restart'],
                'start' => ['freevrrpd start'],
                'stop' => ['freevrrpd stop'],
            ],
            'name' => 'freevrrpd',
            'pidfile' => '/var/run/freevrrpd.pid',
        ];
    }

    return $services;
}

/**
 * Check if freevrrpd is enabled (has VRRP VIPs configured)
 */
function freevrrpd_enabled()
{
    foreach (config_read_array('virtualip', 'vip') as $vip) {
        if ($vip['mode'] == 'vrrp') {
            return true;
        }
    }
    return false;
}

/**
 * Register ngeth devices created by freevrrpd
 */
function freevrrpd_devices()
{
    $devices = [];

    // Scan for ngeth interfaces created by freevrrpd
    exec('/sbin/ifconfig -l', $output, $retval);
    if ($retval == 0 && !empty($output[0])) {
        $interfaces = explode(' ', $output[0]);
        foreach ($interfaces as $interface) {
            if (strpos($interface, 'ngeth') === 0) {
                $devices[] = [
                    'pattern' => $interface,
                    'volatile' => true,
                    'type' => 'vrrp',
                ];
            }
        }
    }

    return $devices;
}

/**
 * Register plugin hooks with OPNsense
 * Called by plugins_configure() to discover available hooks
 */
function freevrrpd_configure()
{
    return [
        'vrrp' => ['freevrrpd_vrrp_handler:0'],
        'filter' => ['freevrrpd_filter_handler:99'],  // Run late to reload anchor rules after filter loads
    ];
}

/**
 * Handler for filter hook - reload anchor rules after filter is configured
 * Priority 99 ensures this runs after the main filter ruleset is loaded
 */
function freevrrpd_filter_handler()
{
    if (freevrrpd_enabled()) {
        // Reload PF rules into the freevrrpd anchor
        // This must happen AFTER the main ruleset is loaded (which creates the anchor)
        configd_run('freevrrpd reload_pf');
    }
}

/**
 * Handler for vrrp hook - called when VIPs change
 */
function freevrrpd_vrrp_handler()
{
    freevrrpd_configure_do(false);

    // Restart or stop service based on whether VRRP VIPs exist
    if (freevrrpd_enabled()) {
        configd_run('freevrrpd restart');
    } else {
        configd_run('freevrrpd stop');
    }
}

/**
 * Load required kernel modules for freevrrpd
 */
function freevrrpd_load_kmod()
{
    // freevrrpd requires ng_ether for netgraph interface bridging
    $modules = ['ng_ether', 'ng_bridge', 'ng_socket'];
    foreach ($modules as $module) {
        exec("/sbin/kldstat -q -m {$module} 2>/dev/null", $output, $retval);
        if ($retval != 0) {
            mwexec("/sbin/kldload {$module}");
        }
    }
}

/**
 * Internal configuration handler
 */
function freevrrpd_configure_do($verbose = false)
{
    if ($verbose) {
        echo "Configuring FreeVRRPd...";
    }

    // Load required kernel modules
    freevrrpd_load_kmod();

    // Regenerate config via configd
    configd_run('template reload OPNsense/Freevrrpd');

    if ($verbose) {
        echo "done.\n";
    }

    return 0;
}

/**
 * Hook called when VIPs change
 */
function freevrrpd_vip_configure($verbose = false, $vip = null)
{
    // Only care about VRRP VIPs
    if ($vip !== null && isset($vip['mode']) && $vip['mode'] != 'vrrp') {
        return 0;
    }

    freevrrpd_configure_do($verbose);

    // Restart service if enabled
    if (freevrrpd_enabled()) {
        configd_run('freevrrpd restart');
    }

    return 0;
}

/**
 * Syslog configuration
 */
function freevrrpd_syslog()
{
    return [
        'freevrrpd' => ['facility' => ['freevrrpd']],
    ];
}

/**
 * Firewall hook - register anchor for VRRP pass rules
 *
 * The anchor is placed at 'fw' 'head' position which appears BEFORE
 * the antispoof rules in the ruleset. This allows traffic from the
 * LAN subnet to pass on ngeth interfaces (created by freevrrpd).
 *
 * Without this, PF's antispoof rules block LAN traffic on ngeth
 * because it expects LAN traffic only on the physical interface.
 */
function freevrrpd_firewall($fw)
{
    // Only register anchor if VRRP VIPs exist
    if (!freevrrpd_enabled()) {
        return;
    }

    // Register anchor at 'fw' 'head' position (before antispoof rules)
    // Priority 0 = earliest within head placement
    // quick=false because we'll use quick in the actual rules
    $fw->registerAnchor('freevrrpd', 'fw', 0, 'head', false, null);
}

/**
 * Get VRRP VIP information for firewall rules
 * Returns array of [interface => subnet] for each VRRP VIP
 */
function freevrrpd_get_vip_subnets()
{
    $result = [];

    foreach (config_read_array('virtualip', 'vip') as $vip) {
        if (($vip['mode'] ?? '') !== 'vrrp') {
            continue;
        }

        $interface = $vip['interface'] ?? '';
        if (empty($interface)) {
            continue;
        }

        // Get the physical interface name
        $realif = get_real_interface($interface);
        if (empty($realif)) {
            continue;
        }

        // Get the subnet for this interface
        $subnet = $vip['subnet'] ?? '';
        $bits = $vip['subnet_bits'] ?? '24';

        if (!empty($subnet)) {
            // Calculate network address from VIP
            $network = gen_subnet($subnet, $bits);
            $result[$realif] = "{$network}/{$bits}";
        }
    }

    return $result;
}
