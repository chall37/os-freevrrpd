# os-freevrrpd

OPNsense plugin for FreeVRRPd - an RFC 2338 compliant VRRP implementation.

## Features

- Multiple VRRP groups (VRIDs)
- VLAN interface support
- Plain text password authentication
- Gratuitous ARP on failover
- Master/backup transition scripts
- VRID dependencies
- NIC health monitoring
- CARP conflict detection
- VIP migration wizard (setup/teardown)
- Automatic firewall rule creation for VRRP interfaces
- Native OPNsense interface registration (ngeth interfaces)

## Requirements

- OPNsense 24.x or later
- FreeBSD 14.x compatible

The plugin bundles the freevrrpd package and installs it automatically.

## Installation

### From package (recommended)
```bash
pkg add os-freevrrpd-1.0.pkg
```

### Manual installation
```bash
# Copy plugin files
cp -r src/opnsense/* /usr/local/opnsense/
cp -r src/etc/* /usr/local/etc/
cp -r src/usr/* /usr/

# Install bundled freevrrpd
pkg add -f /usr/local/share/freevrrpd/freevrrpd.pkg

# Restart configd
service configd restart
```

## Post-Installation Verification

After installation, verify everything is in place:

```bash
# 1. Verify plugin hook file exists
ls /usr/local/etc/inc/plugins.inc.d/freevrrpd.inc

# 2. Verify service registration
pluginctl -s | grep freevrrpd

# 3. Check configd actions
configctl freevrrpd status

# 4. Verify UI is accessible
# Navigate to Services > FreeVRRPd in web interface
```

## Configuration

Access via **Services > FreeVRRPd** in the OPNsense web UI.

### General Settings
- **Enable FreeVRRPd**: Start the VRRP daemon
- **Check CARP Conflict**: Block service start if CARP VIPs are configured

### VRRP Groups
| Field | Description |
|-------|-------------|
| VRID | Virtual Router ID (1-255), must match on all peers |
| Interface | Network interface for VRRP announcements |
| Priority | 0-255, highest priority becomes MASTER (255 = always MASTER) |
| Virtual Addresses | IP/CIDR addresses managed by this VRRP group |
| Password | Plain text auth (max 8 chars), must match on peers |
| Use Virtual MAC | Use RFC-compliant MAC (00:00:5E:00:01:XX) |
| Send Gratuitous ARP | Update neighbor ARP caches on failover |
| Monitor NIC Health | Demote to BACKUP if interface fails |
| Master/Backup Scripts | Scripts to run on state transitions |
| VRID Dependencies | Linked VRIDs that fail over together |

### VIP Migration Wizard

The plugin includes setup and teardown wizards to simplify VIP migration without locking yourself out.

**Setup Wizard** (Convert Interface IP to VIP):
1. Select the source interface (e.g., LAN)
2. Enter the new IP for the interface
3. Configure VRRP settings (VRID, priority, password)
4. Apply - the wizard atomically:
   - Creates a VRRP group with the current interface IP as VIP
   - Changes the interface IP to the new address
   - Starts VRRP service
   - Creates firewall rules for the VRRP interface

**Teardown Wizard** (Remove VIP and Assign to Interface):
1. Select the VRRP group to remove
2. Select the target interface
3. Apply - the wizard atomically:
   - Removes firewall rules for the VRRP interface
   - Stops VRRP for this VRID
   - Assigns the VIP address to the target interface

**Note:** Console access is recommended during migration in case connectivity is lost.

**DHCP Gateway Warning:** When using the wizard to migrate an interface IP to a VIP, DHCP will continue advertising the interface's new IP as the gateway (not the VIP). If you need clients to use the VIP as their gateway, manually update the DHCP configuration after running the wizard:
- Services > DHCPv4 > [Interface] > Gateway: Set to VIP address

### Firewall Rules

When a VRRP group is created (either manually with "Allow VIP Traffic" enabled or via the setup wizard), the plugin creates top-level firewall rules for the ngeth interface:
- IPv4 pass rule: Allow traffic from VRRP network to any
- IPv6 pass rule: Allow traffic from VRRP network to any

These rules appear under **Firewall > Rules > [VRRP interface]** and can be modified or deleted like any other firewall rule.

### Interface Registration

VRRP interfaces (ngeth0, ngeth1, etc.) are automatically registered with OPNsense and appear in:
- **Interfaces > Assignments** (available for assignment)
- **Firewall > Rules** (for per-interface rules)

Interfaces are named "VRRP{serverid}" based on their VRID server ID.

## API

All endpoints require API key authentication.

### Settings
```
GET  /api/freevrrpd/settings/get          # Get all settings
POST /api/freevrrpd/settings/set          # Save settings
GET  /api/freevrrpd/settings/searchVrid   # List VRRP groups
GET  /api/freevrrpd/settings/getVrid/{uuid}
POST /api/freevrrpd/settings/addVrid
POST /api/freevrrpd/settings/setVrid/{uuid}
POST /api/freevrrpd/settings/delVrid/{uuid}
POST /api/freevrrpd/settings/toggleVrid/{uuid}
GET  /api/freevrrpd/settings/checkCarp    # Check for CARP conflicts
```

### Service Control
```
POST /api/freevrrpd/service/start
POST /api/freevrrpd/service/stop
POST /api/freevrrpd/service/restart
POST /api/freevrrpd/service/reconfigure
GET  /api/freevrrpd/service/status
```

### Wizard
```
GET  /api/freevrrpd/wizard/getInterfaces     # List interfaces with current IPs
GET  /api/freevrrpd/wizard/getVrids          # List VRRP groups for selection
POST /api/freevrrpd/wizard/convertToVip      # Setup wizard action
POST /api/freevrrpd/wizard/convertFromVip    # Teardown wizard action
```

## CARP Conflict

VRRP and CARP both manage virtual IPs and will conflict if run simultaneously. By default, the plugin blocks service start if CARP VIPs are detected. Disable "Check CARP Conflict" only if you understand the implications.

## Kernel Modules

FreeVRRPd requires netgraph modules which are loaded automatically on service start:
- ng_ether
- ng_bridge
- ng_eiface

## Architecture

The plugin integrates with OPNsense via:

- **MVC Framework**: Controllers, models, and views under `/usr/local/opnsense/mvc/`
- **Configd Actions**: Service control via `/usr/local/opnsense/service/conf/actions.d/`
- **Cleanup Script**: `/usr/local/opnsense/scripts/OPNsense/Freevrrpd/cleanup.sh` handles netgraph state recovery
- **Plugin Hooks**: `/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc` provides:
  - `freevrrpd_devices()` - Register ngeth device pattern
  - `freevrrpd_interfaces()` - Enumerate ngeth interfaces for assignment
  - `freevrrpd_services()` - Register service for status/control
  - `freevrrpd_syslog()` - Configure syslog facility
  - `freevrrpd_create_firewall_rules()` - Create top-level firewall rules
  - `freevrrpd_delete_firewall_rules()` - Remove firewall rules

## Troubleshooting

### Service Won't Start ("Address already in use")

If freevrrpd fails to start with "cannot create an eiface/ether netgraph interface: Address already in use", stale netgraph state exists from a previous crash:

```bash
# Clean up stale state
configctl freevrrpd cleanup

# Then start the service
configctl freevrrpd start
```

### Multiple ngeth Interfaces

If you see multiple ngeth interfaces (`ifconfig -l | grep ngeth`), run cleanup:

```bash
configctl freevrrpd stop
configctl freevrrpd cleanup
configctl freevrrpd start
```

### VIP Not Reachable

1. Check interface assignment exists: Interfaces > Assignments
2. Check firewall rules exist: Firewall > Rules > [VRRP interface]
3. Verify rules are loaded: `pfctl -sr | grep -i vrrp`
4. Temporarily allow all traffic: `echo "pass quick on ngethX all" | pfctl -m -f -`

### freevrrpd at 100% CPU

This typically indicates netgraph state conflict. Stop the service and clean up:

```bash
pkill -9 freevrrpd
configctl freevrrpd cleanup
configctl freevrrpd start
```

### Logs

Check freevrrpd logs:
```bash
tail -f /var/log/system/latest.log | grep -i vrrp
```

## Interoperability

Tested compatible with:
- MikroTik RouterOS VRRP
- Other RFC 2338 compliant implementations

## License

BSD-2-Clause (same as FreeVRRPd)

## Links

- [FreeVRRPd](https://freevrrpd.sourceforge.net/)
- [OPNsense Plugin Development](https://docs.opnsense.org/development/examples/helloworld.html)
