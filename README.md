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
cp -r src/usr/* /usr/

# Install bundled freevrrpd
pkg add -f /usr/local/share/freevrrpd/freevrrpd.pkg

# Restart configd
service configd restart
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

## CARP Conflict

VRRP and CARP both manage virtual IPs and will conflict if run simultaneously. By default, the plugin blocks service start if CARP VIPs are detected. Disable "Check CARP Conflict" only if you understand the implications.

## Kernel Modules

FreeVRRPd requires netgraph modules which are loaded automatically on service start:
- ng_ether
- ng_bridge
- ng_eiface

## Interoperability

Tested compatible with:
- MikroTik RouterOS VRRP
- Other RFC 2338 compliant implementations

## License

BSD-2-Clause (same as FreeVRRPd)

## Links

- [FreeVRRPd](https://freevrrpd.sourceforge.net/)
- [OPNsense Plugin Development](https://docs.opnsense.org/development/examples/helloworld.html)
