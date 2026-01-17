#!/usr/local/bin/php
<?php

/*
 * FreeVRRPd Plugin - Core Patcher
 *
 * Patches OPNsense core files to support VRRP VIP mode.
 * All patches are idempotent - safe to run multiple times.
 *
 * Usage: php patch_core.php [--check|--apply|--revert]
 *   --check   Check if patches are needed (exit 0 if clean, 1 if needs patching)
 *   --apply   Apply patches (default)
 *   --revert  Revert patches from .freevrrpd.bak files
 */

define('VIP_XML', '/usr/local/opnsense/mvc/app/models/OPNsense/Interfaces/Vip.xml');
define('INTERFACES_INC', '/usr/local/etc/inc/interfaces.inc');
define('RECONFIGURE_VIPS', '/usr/local/opnsense/scripts/interfaces/reconfigure_vips.php');
define('VIP_SETTINGS', '/usr/local/opnsense/mvc/app/controllers/OPNsense/Interfaces/Api/VipSettingsController.php');
define('VIP_FORM', '/usr/local/opnsense/mvc/app/controllers/OPNsense/Interfaces/forms/dialogVip.xml');
define('VIP_VIEW', '/usr/local/opnsense/mvc/app/views/OPNsense/Interface/vip.volt');

$mode = 'apply';
if (isset($argv[1])) {
    $mode = ltrim($argv[1], '-');
}

if ($mode === 'revert') {
    revert_all();
    exit(0);
}

if ($mode === 'check') {
    $needed = check_patches_needed();
    exit($needed ? 1 : 0);
}

// Apply mode
apply_all();
exit(0);

// ============================================================================
// Main functions
// ============================================================================

function check_patches_needed(): bool
{
    $needed = false;

    // Check Vip.xml
    $content = @file_get_contents(VIP_XML);
    if ($content && (strpos($content, '<vrrp>VRRP</vrrp>') === false || strpos($content, '<vrrp_vrid') === false)) {
        echo "Vip.xml needs patching\n";
        $needed = true;
    }

    // Check interfaces.inc
    $content = @file_get_contents(INTERFACES_INC);
    if ($content && strpos($content, "\$vip['mode'] != 'vrrp'") === false) {
        echo "interfaces.inc needs patching\n";
        $needed = true;
    }

    // Check reconfigure_vips.php
    $content = @file_get_contents(RECONFIGURE_VIPS);
    if ($content && strpos($content, "case 'vrrp':") === false) {
        echo "reconfigure_vips.php needs patching\n";
        $needed = true;
    }

    // Check VipSettingsController.php
    $content = @file_get_contents(VIP_SETTINGS);
    if ($content && strpos($content, 'freevrrpdVrrpOnInterface') === false) {
        echo "VipSettingsController.php needs patching\n";
        $needed = true;
    }

    // Check dialogVip.xml
    $content = @file_get_contents(VIP_FORM);
    if ($content && strpos($content, 'vip.vrrp_vrid') === false) {
        echo "dialogVip.xml needs patching\n";
        $needed = true;
    }

    // Check vip.volt
    $content = @file_get_contents(VIP_VIEW);
    if ($content && strpos($content, 'value="vrrp"') === false) {
        echo "vip.volt needs patching\n";
        $needed = true;
    }

    if (!$needed) {
        echo "All patches already applied\n";
    }

    return $needed;
}

function apply_all(): void
{
    echo "FreeVRRPd: Applying core patches...\n";

    patch_vip_xml();
    patch_interfaces_inc();
    patch_reconfigure_vips();
    patch_vip_settings_controller();
    patch_dialog_vip_xml();
    patch_vip_volt();

    echo "FreeVRRPd: Core patches applied.\n";
}

function revert_all(): void
{
    echo "FreeVRRPd: Reverting core patches...\n";

    $files = [VIP_XML, INTERFACES_INC, RECONFIGURE_VIPS, VIP_SETTINGS, VIP_FORM, VIP_VIEW];

    foreach ($files as $file) {
        $backup = $file . '.freevrrpd.bak';
        if (file_exists($backup)) {
            echo "  Restoring " . basename($file) . "...\n";
            rename($backup, $file);
        }
    }

    echo "FreeVRRPd: Core patches reverted.\n";
}

function backup_file(string $file): void
{
    $backup = $file . '.freevrrpd.bak';
    if (!file_exists($backup)) {
        // Preserve permissions when creating backup
        $perms = fileperms($file);
        copy($file, $backup);
        if ($perms !== false) {
            chmod($backup, $perms);
        }
    }
}

function write_file(string $file, string $content): void
{
    // Atomic write preserving permissions:
    // 1. Write to temp file
    // 2. Set permissions on temp file
    // 3. Rename (atomic on same filesystem)
    $tmp = $file . '.freevrrpd.tmp';
    $perms = fileperms($file);
    file_put_contents($tmp, $content);
    if ($perms !== false) {
        chmod($tmp, $perms);
    }
    rename($tmp, $file);
}

// ============================================================================
// Individual patchers
// ============================================================================

function patch_vip_xml(): void
{
    $file = VIP_XML;
    $content = file_get_contents($file);

    if (strpos($content, '<vrrp>VRRP</vrrp>') !== false && strpos($content, '<vrrp_vrid') !== false) {
        echo "  Vip.xml: already patched\n";
        return;
    }

    backup_file($file);

    // Add VRRP mode option after proxyarp
    if (strpos($content, '<vrrp>VRRP</vrrp>') === false) {
        $content = str_replace(
            '<proxyarp>Proxy ARP</proxyarp>',
            "<proxyarp>Proxy ARP</proxyarp>\n                    <vrrp>VRRP</vrrp>",
            $content
        );
    }

    // Add VRRP fields after nosync (before address) if not present
    if (strpos($content, '<vrrp_vrid') === false) {
        $vrrp_fields = <<<'XML'
            <vrrp_vrid type="IntegerField">
                <MinimumValue>1</MinimumValue>
                <MaximumValue>255</MaximumValue>
                <ValidationMessage>VRID must be between 1 and 255</ValidationMessage>
            </vrrp_vrid>
            <vrrp_priority type="IntegerField">
                <Default>100</Default>
                <MinimumValue>1</MinimumValue>
                <MaximumValue>254</MaximumValue>
                <ValidationMessage>Priority must be between 1 and 254</ValidationMessage>
            </vrrp_priority>
            <vrrp_password type="TextField">
                <Mask>/^.{0,8}$/</Mask>
                <ValidationMessage>Password must be 8 characters or less</ValidationMessage>
            </vrrp_password>
            <vrrp_carriertimeout type="IntegerField">
                <Default>10</Default>
                <MinimumValue>0</MinimumValue>
                <MaximumValue>300</MaximumValue>
                <ValidationMessage>Carrier timeout must be between 0 and 300</ValidationMessage>
            </vrrp_carriertimeout>
            <vrrp_spanningtreelatency type="IntegerField">
                <Default>0</Default>
                <MinimumValue>0</MinimumValue>
                <MaximumValue>300</MaximumValue>
                <ValidationMessage>Spanning tree latency must be between 0 and 300</ValidationMessage>
            </vrrp_spanningtreelatency>
            <vrrp_monitoredcircuits type="BooleanField">
                <Default>1</Default>
            </vrrp_monitoredcircuits>
            <vrrp_mcclearerrorscount type="IntegerField">
                <Default>3600</Default>
                <MinimumValue>0</MinimumValue>
                <MaximumValue>86400</MaximumValue>
                <ValidationMessage>Clear errors count must be between 0 and 86400</ValidationMessage>
            </vrrp_mcclearerrorscount>
            <vrrp_vridsdep type="TextField">
                <Mask>/^[0-9,\s]*$/</Mask>
                <ValidationMessage>VRID dependencies must be comma-separated numbers</ValidationMessage>
            </vrrp_vridsdep>
            <vrrp_masterscript type="TextField"/>
            <vrrp_backupscript type="TextField"/>
            <address type="TextField" volatile="true"/>
XML;
        $content = str_replace(
            '<address type="TextField" volatile="true"/>',
            $vrrp_fields,
            $content
        );
    }

    write_file($file, $content);
    echo "  Vip.xml: patched\n";
}

function patch_interfaces_inc(): void
{
    $file = INTERFACES_INC;
    $content = file_get_contents($file);

    if (strpos($content, "\$vip['mode'] != 'vrrp'") !== false) {
        echo "  interfaces.inc: already patched\n";
        return;
    }

    backup_file($file);

    // Add vrrp to the whitelist check
    // Original: if ($vip['mode'] != 'ipalias' && $vip['mode'] != 'carp') {
    // New:      if ($vip['mode'] != 'ipalias' && $vip['mode'] != 'carp' && $vip['mode'] != 'vrrp') {
    $content = str_replace(
        "\$vip['mode'] != 'ipalias' && \$vip['mode'] != 'carp')",
        "\$vip['mode'] != 'ipalias' && \$vip['mode'] != 'carp' && \$vip['mode'] != 'vrrp')",
        $content
    );

    write_file($file, $content);
    echo "  interfaces.inc: patched\n";
}

function patch_reconfigure_vips(): void
{
    $file = RECONFIGURE_VIPS;
    $content = file_get_contents($file);

    if (strpos($content, "case 'vrrp':") !== false) {
        echo "  reconfigure_vips.php: already patched\n";
        return;
    }

    backup_file($file);

    // 1. Add require_once("plugins.inc") after util.inc
    $content = str_replace(
        'require_once("util.inc");',
        "require_once(\"util.inc\");\nrequire_once(\"plugins.inc\");",
        $content
    );

    // 2. Add $vrrp = false after $proxyarp = false
    $content = str_replace(
        '$proxyarp = false;',
        "\$proxyarp = false;\n\$vrrp = false;",
        $content
    );

    // 3. Add case 'vrrp' before default
    $vrrp_case = <<<'PHP'
                case 'vrrp':
                    // VRRP VIPs are managed by freevrrpd daemon
                    $vrrp = true;
                    break;
                default:
PHP;
    $content = str_replace(
        "                default:\n                    // obsolete modes",
        $vrrp_case . "\n                    // obsolete modes",
        $content
    );

    // 4. Add if ($vrrp) block before if ($proxyarp)
    $vrrp_block = <<<'PHP'
if ($vrrp) {
    plugins_configure('vrrp');
}

if ($proxyarp) {
PHP;
    $content = str_replace(
        "if (\$proxyarp) {\n    interface_proxyarp_configure();",
        $vrrp_block . "\n    interface_proxyarp_configure();",
        $content
    );

    write_file($file, $content);
    echo "  reconfigure_vips.php: patched\n";
}

function patch_vip_settings_controller(): void
{
    $file = VIP_SETTINGS;
    $content = file_get_contents($file);

    if (strpos($content, 'freevrrpdVrrpOnInterface') !== false) {
        echo "  VipSettingsController.php: already patched\n";
        return;
    }

    backup_file($file);

    // Add helper methods for CARP/VRRP exclusivity check after getVipOverlay()
    $helper_methods = <<<'PHP'

    // ========== FreeVRRPd Plugin Methods ==========

    private function freevrrpdVrrpOnInterface($interface)
    {
        if (empty($interface)) {
            return false;
        }
        foreach ($this->getModel()->vip->iterateItems() as $vip) {
            if ((string)$vip->mode === 'vrrp' && (string)$vip->interface === $interface) {
                return true;
            }
        }
        return false;
    }

    private function freevrrpdCarpOnInterface($interface)
    {
        if (empty($interface)) {
            return false;
        }
        foreach ($this->getModel()->vip->iterateItems() as $vip) {
            if ((string)$vip->mode === 'carp' && (string)$vip->interface === $interface) {
                return true;
            }
        }
        return false;
    }

    // ========== End FreeVRRPd Plugin Methods ==========
PHP;

    // Insert after getVipOverlay closing brace
    $content = preg_replace(
        '/(private function getVipOverlay\(\)\s*\{.*?return \$overlay;\s*\})/s',
        '$1' . $helper_methods,
        $content
    );

    // Modify setItemAction - add CARP/VRRP exclusivity check
    $old_set_return = "return \$this->handleFormValidations(\$this->setBase('vip', 'vip', \$uuid, \$this->getVipOverlay()));";
    $new_set_return = <<<'PHP'
// FreeVRRPd: CARP/VRRP exclusivity check
        $post_interface = $_POST['vip']['interface'] ?? '';
        if (!empty($_POST['vip']['mode']) && $_POST['vip']['mode'] === 'carp' &&
            $this->freevrrpdVrrpOnInterface($post_interface)) {
            return [
                'result' => 'failed',
                'validations' => ['vip.mode' => [gettext('CARP and VRRP cannot coexist on the same interface.')]]
            ];
        }
        if (!empty($_POST['vip']['mode']) && $_POST['vip']['mode'] === 'vrrp' &&
            $this->freevrrpdCarpOnInterface($post_interface)) {
            return [
                'result' => 'failed',
                'validations' => ['vip.mode' => [gettext('VRRP and CARP cannot coexist on the same interface.')]]
            ];
        }

        return $this->handleFormValidations($this->setBase('vip', 'vip', $uuid, $this->getVipOverlay()));
PHP;
    $content = str_replace($old_set_return, $new_set_return, $content);

    // Modify addItemAction - add CARP/VRRP exclusivity check
    $old_add_return = "return \$this->handleFormValidations(\$this->addBase('vip', 'vip', \$this->getVipOverlay()));";
    $new_add_return = <<<'PHP'
// FreeVRRPd: CARP/VRRP exclusivity check
        $post_interface = $_POST['vip']['interface'] ?? '';
        if (!empty($_POST['vip']['mode']) && $_POST['vip']['mode'] === 'carp' &&
            $this->freevrrpdVrrpOnInterface($post_interface)) {
            return [
                'result' => 'failed',
                'validations' => ['vip.mode' => [gettext('CARP and VRRP cannot coexist on the same interface.')]]
            ];
        }
        if (!empty($_POST['vip']['mode']) && $_POST['vip']['mode'] === 'vrrp' &&
            $this->freevrrpdCarpOnInterface($post_interface)) {
            return [
                'result' => 'failed',
                'validations' => ['vip.mode' => [gettext('VRRP and CARP cannot coexist on the same interface.')]]
            ];
        }

        return $this->handleFormValidations($this->addBase('vip', 'vip', $this->getVipOverlay()));
PHP;
    $content = str_replace($old_add_return, $new_add_return, $content);

    write_file($file, $content);
    echo "  VipSettingsController.php: patched\n";
}

function patch_dialog_vip_xml(): void
{
    $file = VIP_FORM;
    $content = file_get_contents($file);

    if (strpos($content, 'vip.vrrp_vrid') !== false) {
        echo "  dialogVip.xml: already patched\n";
        return;
    }

    backup_file($file);

    // Add VRRP settings fields before the descr field
    $vrrp_fields = <<<'XML'
    <field>
        <type>header</type>
        <label>VRRP Settings</label>
        <style>mode mode_vrrp</style>
    </field>
    <field>
        <id>vip.vrrp_vrid</id>
        <label>VRID</label>
        <type>text</type>
        <style>mode mode_vrrp</style>
        <help>Virtual Router ID (1-255). Must be unique per interface.</help>
    </field>
    <field>
        <id>vip.vrrp_priority</id>
        <label>Priority</label>
        <type>text</type>
        <style>mode mode_vrrp</style>
        <help>Router priority (1-254). Higher value = more likely to become master.</help>
    </field>
    <field>
        <id>vip.vrrp_password</id>
        <label>Password</label>
        <type>password</type>
        <style>mode mode_vrrp</style>
        <help>Simple text authentication password (max 8 characters, optional).</help>
    </field>
    <field>
        <id>vip.vrrp_monitoredcircuits</id>
        <label>Monitored Circuits</label>
        <type>checkbox</type>
        <style>mode mode_vrrp</style>
        <help>Enable interface/duplex monitoring (recommended).</help>
    </field>
    <field>
        <id>vip.vrrp_carriertimeout</id>
        <label>Carrier Timeout</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Seconds to wait after link comes up before VRRP resumes (0-300).</help>
    </field>
    <field>
        <id>vip.vrrp_spanningtreelatency</id>
        <label>Spanning Tree Latency</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Extra delay for STP convergence on switches (0-300 seconds).</help>
    </field>
    <field>
        <id>vip.vrrp_mcclearerrorscount</id>
        <label>MC Clear Errors Count</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Checks before resetting monitored circuit errors (0-86400).</help>
    </field>
    <field>
        <id>vip.vrrp_vridsdep</id>
        <label>VRID Dependencies</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Comma-separated VRIDs to demote with this VIP (e.g., 2,3).</help>
    </field>
    <field>
        <id>vip.vrrp_masterscript</id>
        <label>Master Script</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Script to run when becoming MASTER.</help>
    </field>
    <field>
        <id>vip.vrrp_backupscript</id>
        <label>Backup Script</label>
        <type>text</type>
        <style>mode mode_vrrp advanced</style>
        <help>Script to run when becoming BACKUP.</help>
    </field>
    <field>
        <id>vip.descr</id>
XML;

    // Insert before the vip.descr field
    $content = preg_replace(
        '/(\s*)<field>\s*<id>vip\.descr<\/id>/s',
        $vrrp_fields,
        $content,
        1
    );

    write_file($file, $content);
    echo "  dialogVip.xml: patched\n";
}

function patch_vip_volt(): void
{
    $file = VIP_VIEW;
    $content = file_get_contents($file);

    if (strpos($content, 'value="vrrp"') !== false) {
        echo "  vip.volt: already patched\n";
        return;
    }

    backup_file($file);

    // Add VRRP option after proxyarp in the filter dropdown
    $content = str_replace(
        "<option value=\"proxyarp\">{{ lang._('Proxy ARP') }}</option>",
        "<option value=\"proxyarp\">{{ lang._('Proxy ARP') }}</option>\n              <option value=\"vrrp\">{{ lang._('VRRP') }}</option>",
        $content
    );

    write_file($file, $content);
    echo "  vip.volt: patched\n";
}
