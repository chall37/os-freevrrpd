# Project Handoff - FreeVRRPd Plugin

## Current State (2026-01-12)

### Completed Phases
| Phase | Status | Notes |
|-------|--------|-------|
| 1. Config Template | DONE | Removed non-existent freevrrpd options |
| 2. Interface/Firewall | DONE | Auto-creates interface assignments, FW rules |
| 3. README | DONE | Installation and usage docs |
| 4. Cleanup/Recovery | DONE | cleanup.sh handles netgraph orphans |
| 5. 100% CPU | DONE | Resolved by cleanup |
| 6. DHCP Gateway | DONE | Wizard adds to no_interface, ngeth serves DHCP |
| 7. Package | DONE | os-freevrrpd-1.0.1.pkg |
| 8. Interface Lifecycle | DONE | sync_interfaces.php |

### Latest Release
- **Version:** 1.0.1
- **Commit:** 3ee0d77
- **Package:** os-freevrrpd-1.0.1.pkg
- **Repo:** https://gitea.notyourz.org/hall/os-freevrrpd

## What Works
1. Manual VRID creation via UI (Services > FreeVRRPd)
2. Wizard to convert existing interface IP to VIP
3. Wizard teardown (convertFromVip)
4. DHCP gateway correctly points to VIP after wizard
5. Interface assignments auto-created for ngeth
6. Firewall rules auto-created
7. Cleanup on service stop

## Known Limitations
1. DHCP handling only works with dnsmasq (not ISC DHCP/Kea)
2. Interface-tagged dhcp-ranges won't work with VRRP (need untagged)
3. Single VRID per interface (freevrrpd limitation)

## Environment

### Dev OPNsense
- IP: 192.168.10.25
- VM: 110 (OPNsense-Dev) on Proxmox
- API: HTTP only (not HTTPS)
- SSH: `ssh root@192.168.10.25`

### Prod OPNsense
- IP: 192.168.10.1
- VM: 108
- DO NOT TOUCH without permission

### Test Environment
- Proxmox bridge: vmbr99 (isolated)
- Test container: CT 200 (Alpine)
- OPT1 interface on dev: vtnet1, 10.99.99.0/24

## Quick Commands

```bash
# Deploy to dev
./deploy.sh 192.168.10.25

# Check VRRP status
ssh root@192.168.10.25 'configctl freevrrpd status'

# View ngeth interfaces
ssh root@192.168.10.25 'ifconfig -l | tr " " "\n" | grep ngeth'

# Check dnsmasq DHCP binding
ssh root@192.168.10.25 'sockstat -4l -p 67'

# Cleanup orphaned netgraph
ssh root@192.168.10.25 'configctl freevrrpd cleanup'

# Restart dnsmasq
ssh root@192.168.10.25 'configctl dnsmasq restart'
```

## Files Changed in v1.0.1
- WizardController.php - DHCP gateway handling
- freevrrpd.inc - interface/firewall integration
- actions_freevrrpd.conf - cleanup/sync actions
- freevrrpd.conf template - removed bad options
- NEW: cleanup.sh
- NEW: sync_interfaces.php

## Next Steps (if any)
- Production deployment testing
- Multi-VRID testing
- HA pair testing with actual failover
