# os-freevrrpd; or, Quit Your CARPing

OPNsense plugin for FreeVRRPd - an RFC 2338 compliant VRRP implementation.

## What It Does

Creates virtual IPs (VIPs) that automatically failover between routers. When the master router fails, the backup takes over the VIP within seconds - clients see no IP change.

Uses FreeBSD's netgraph to create virtual interfaces (ngeth) that hold the VIP addresses.

## Features

- Multiple VRRP groups (VRIDs)
- VLAN interface support
- Password authentication
- Gratuitous ARP on failover
- Master/backup transition scripts
- VRID dependencies (linked failover)
- NIC health monitoring
- CARP conflict detection
- VIP migration wizard
- Automatic firewall rules for VRRP interfaces

## Requirements

- OPNsense 24.x or later
- FreeBSD 14.x compatible

The plugin bundles freevrrpd and installs it automatically.

## Installation

```bash
pkg add os-freevrrpd-1.0.pkg
```

Verify:
```bash
pluginctl -s | grep freevrrpd
configctl freevrrpd status
```

Then access **Services > FreeVRRPd** in the web UI.

## Quick Start

### Manual VRRP Setup

1. Go to **Services > FreeVRRPd > VRIDs**
2. Add a new VRID with:
   - VRID number (must match on all peers)
   - Interface
   - Priority (higher = more likely to be master)
   - Virtual IP address(es)
   - Password (must match on peers)
3. Enable FreeVRRPd in General Settings
4. Repeat on peer router(s) with same VRID/VIP but different priority

### VIP Migration Wizard

Converts an existing interface IP to a VIP without locking yourself out:

**Setup** (Services > FreeVRRPd > Setup Wizard):
1. Select interface (e.g., LAN with 192.168.1.1)
2. Enter new IP for the physical interface (e.g., 192.168.1.2)
3. Set VRID, priority, password
4. Apply - the wizard:
   - Creates VRRP group with current IP as VIP
   - Changes interface to new IP
   - Handles DHCP so clients get VIP as gateway

**Teardown** (Services > FreeVRRPd > Teardown Wizard):
1. Select VRRP group to remove
2. Select target interface
3. Apply - VIP is assigned to interface, VRRP group removed

**Note:** Console access recommended during migration. The wizard warns if your session will drop.

## CARP Conflict

VRRP and CARP both manage virtual IPs and will conflict. By default, the plugin blocks start if CARP VIPs exist.

## Troubleshooting

**Service won't start ("Address already in use")**:
```bash
configctl freevrrpd cleanup
configctl freevrrpd start
```

**VIP not reachable**: Check Firewall > Rules > [VRRP interface] for allow rules.

**Wizard failed**: Use `forceCleanup=1` parameter to rollback and retry, or see [docs/internals.md](docs/internals.md).

## Documentation

- [Internals & API Reference](docs/internals.md) - Architecture, full API docs, wizard state machine, advanced troubleshooting

## Interoperability

Compatible with MikroTik RouterOS VRRP and other RFC 2338 implementations.

## License

BSD-2-Clause

## Links

- [FreeVRRPd](https://freevrrpd.sourceforge.net/)
- [OPNsense Plugin Development](https://docs.opnsense.org/development/examples/helloworld.html)
