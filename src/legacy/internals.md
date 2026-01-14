# FreeVRRPd Plugin Internals

Technical documentation for developers and advanced troubleshooting.

## Architecture

The plugin integrates with OPNsense via:

- **MVC Framework**: Controllers, models, and views under `/usr/local/opnsense/mvc/`
- **Configd Actions**: Service control via `/usr/local/opnsense/service/conf/actions.d/`
- **Cleanup Script**: `/usr/local/opnsense/scripts/OPNsense/Freevrrpd/cleanup.sh` handles netgraph state recovery
- **Plugin Hooks**: `/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc`
- **Wizard State**: `/var/db/freevrrpd/` stores wizard state and lock files

### Plugin Hook Functions

`freevrrpd.inc` provides:

| Function | Purpose |
|----------|---------|
| `freevrrpd_devices()` | Register ngeth device pattern |
| `freevrrpd_interfaces()` | Enumerate ngeth interfaces for assignment |
| `freevrrpd_services()` | Register service for status/control |
| `freevrrpd_syslog()` | Configure syslog facility |
| `freevrrpd_create_firewall_rules()` | Create top-level firewall rules |
| `freevrrpd_delete_firewall_rules()` | Remove firewall rules |
| `freevrrpd_create_firewall_rules_with_token()` | Create rules with wizard token for tracking |
| `freevrrpd_delete_firewall_rules_by_token()` | Delete rules by wizard token |

### Kernel Modules

FreeVRRPd requires netgraph modules (loaded automatically on service start):
- `ng_ether`
- `ng_bridge`
- `ng_eiface`

### File Locations

| File | Location on OPNsense |
|------|---------------------|
| Config | `/usr/local/etc/freevrrpd.conf` |
| Plugin hook | `/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc` |
| MVC | `/usr/local/opnsense/mvc/app/.../Freevrrpd/` |
| Scripts | `/usr/local/opnsense/scripts/OPNsense/Freevrrpd/` |
| Bundled pkg | `/usr/local/share/freevrrpd/freevrrpd.pkg` |
| Wizard state | `/var/db/freevrrpd/wizard_state_{interface}.json` |
| Wizard locks | `/var/db/freevrrpd/wizard_lock_{interface}` |

---

## API Reference

All endpoints require API key authentication.

### Settings Endpoints

```
GET  /api/freevrrpd/settings/get              # Get all settings
POST /api/freevrrpd/settings/set              # Save settings
GET  /api/freevrrpd/settings/searchVrid       # List VRRP groups
GET  /api/freevrrpd/settings/getVrid/{uuid}
POST /api/freevrrpd/settings/addVrid
POST /api/freevrrpd/settings/setVrid/{uuid}
POST /api/freevrrpd/settings/delVrid/{uuid}
POST /api/freevrrpd/settings/toggleVrid/{uuid}
GET  /api/freevrrpd/settings/checkCarp        # Check for CARP conflicts
```

### Service Endpoints

```
POST /api/freevrrpd/service/start
POST /api/freevrrpd/service/stop
POST /api/freevrrpd/service/restart
POST /api/freevrrpd/service/reconfigure
GET  /api/freevrrpd/service/status
```

### Wizard Endpoints

```
GET  /api/freevrrpd/wizard/getInterfaces      # List interfaces with current IPs
GET  /api/freevrrpd/wizard/getVrids           # List VRRP groups for selection
POST /api/freevrrpd/wizard/convertToVip       # Setup wizard action
POST /api/freevrrpd/wizard/convertFromVip     # Teardown wizard action
```

#### convertToVip Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| interface | string | Yes | Interface name (e.g., "lan") |
| newIp | string | Yes | New IP for the physical interface |
| newSubnet | string | Yes | Subnet mask (e.g., "24") |
| vrid | int | Yes | VRRP Router ID (1-255) |
| priority | int | Yes | VRRP priority (0-255) |
| password | string | No | VRRP password |
| forceCleanup | int | No | Set to 1 to rollback failed prior state and retry |
| resume | int | No | Set to 1 to resume from last completed step (not yet implemented) |

#### convertFromVip Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| vridUuid | string | Yes | UUID of the VRID to remove |
| targetInterface | string | Yes | Interface to assign the VIP to |
| forceCleanup | int | No | Set to 1 to rollback failed prior state and retry |

---

## Wizard State Machine

The wizard uses an explicit state machine to handle failures gracefully.

### State Files

- **State file**: `/var/db/freevrrpd/wizard_state_{interface}.json`
- **Lock file**: `/var/db/freevrrpd/wizard_lock_{interface}`

Lock semantics use `flock()` which automatically releases when the process exits.

### Wizard States

| State | Description |
|-------|-------------|
| `in_progress` | Wizard is running |
| `completed` | All steps succeeded, state file cleared |
| `failed` | A step failed, rollback will be attempted |
| `rolling_back` | Rollback in progress |
| `rolled_back` | Rollback succeeded, system restored |
| `rollback_partial` | Config restored but runtime cleanup failed |
| `rollback_failed` | Critical rollback failure, manual intervention needed |
| `completed_needs_repair` | Config applied but runtime health check failed |

### Execution Steps (convertToVip)

1. **preflight** - Validate preconditions (no state file created if fails)
2. **config_committed** - Create VRID, change interface IP, create firewall rules, modify DHCP, save config
3. **interface_reconfigured** - Apply interface changes via `configctl interface reconfigure`
4. **freevrrpd_restarted** - Start VRRP service
5. **wait_for_ngeth** - Wait for ngeth interface with VIP to appear (up to 20 seconds)
6. **filter_reloaded** - Reload firewall rules
7. **dhcp_restarted** - Restart dnsmasq (if DHCP was modified)

### Three-Phase Commit

The `config_committed` step uses a three-phase commit to minimize crash windows:

1. **Phase 1 - Allocate & Persist**: Allocate identifiers (VRID UUID, interface key) and persist to state file before any config mutations
2. **Phase 2 - Apply Mutations**: Apply all config changes (VRID, interface IP, firewall rules, DHCP)
3. **Phase 3 - Save**: Single `Config::save()` call

This ensures rollback always knows what was created, even if crash occurs mid-commit.

### Token-Based Identification

The wizard generates a unique token per run (e.g., `FreeVRRPd-lan-20260112-143052-a7f3b2c1`) embedded in:
- VRID descriptions: `[FreeVRRPd-lan-...]`
- Firewall rule descriptions: `VRRP1 allow LAN [FreeVRRPd-lan-...]`

This enables reliable rollback even if config indices shift between commit and rollback.

### State File Structure

```json
{
  "version": 1,
  "interface": "lan",
  "state": "in_progress",
  "startedAt": "2026-01-12T10:00:00Z",
  "updatedAt": "2026-01-12T10:00:05Z",
  "error": null,
  "wizardToken": "FreeVRRPd-lan-20260112-100000-a7f3b2c1",
  "params": {
    "newIp": "192.168.10.2",
    "newSubnet": "24",
    "vrid": 1,
    "priority": 100,
    "password": ""
  },
  "before": {
    "interfaceIp": "192.168.10.1",
    "interfaceSubnet": "24"
  },
  "steps": {
    "preflight": { "state": "completed", "data": {} },
    "config_committed": {
      "state": "completed",
      "data": {
        "vridUuid": "abc-123-def",
        "interfaceAssignmentKey": "vrrp1",
        "dhcp": {
          "modified": true,
          "priorNoInterface": "wan",
          "newNoInterface": "wan,lan"
        }
      }
    },
    "interface_reconfigured": { "state": "in_progress", "data": {} },
    "freevrrpd_restarted": { "state": "pending", "data": {} },
    "wait_for_ngeth": { "state": "pending", "data": { "expectedVip": "192.168.10.1" } },
    "filter_reloaded": { "state": "pending", "data": {} },
    "dhcp_restarted": { "state": "pending", "data": {} }
  }
}
```

### Rollback Policy

**Best-effort config restore**: If service stop fails during rollback, config restore still proceeds. Rationale:
- Restored config is valuable - next manual restart uses correct config
- A stuck service with correct config is more recoverable than stuck service + wrong config

Rollback outcomes:
- `rolled_back` - Full success, system restored
- `rollback_partial` - Config restored but runtime cleanup failed (e.g., service wouldn't stop)
- `rollback_failed` - Critical failure (config couldn't be restored), manual intervention required

---

## Troubleshooting

### Service Won't Start ("Address already in use")

Stale netgraph state from a previous crash:

```bash
configctl freevrrpd cleanup
configctl freevrrpd start
```

### Multiple ngeth Interfaces

```bash
configctl freevrrpd stop
configctl freevrrpd cleanup
configctl freevrrpd start
```

### VIP Not Reachable

1. Check interface assignment: Interfaces > Assignments
2. Check firewall rules: Firewall > Rules > [VRRP interface]
3. Verify rules loaded: `pfctl -sr | grep -i vrrp`
4. Temporary allow all: `echo "pass quick on ngethX all" | pfctl -m -f -`

### freevrrpd at 100% CPU

Netgraph state conflict:

```bash
pkill -9 freevrrpd
configctl freevrrpd cleanup
configctl freevrrpd start
```

### Wizard Stuck or Failed

```bash
# Check state file
ls -la /var/db/freevrrpd/wizard_state_*.json
cat /var/db/freevrrpd/wizard_state_lan.json | jq .

# Force cleanup via API
curl -u "key:secret" "http://opnsense/api/freevrrpd/wizard/convertToVip" \
  -d "interface=lan&newIp=192.168.1.2&newSubnet=24&vrid=1&priority=100&forceCleanup=1"

# Or manual cleanup
configctl freevrrpd stop
configctl freevrrpd cleanup
rm /var/db/freevrrpd/wizard_state_lan.json
rm /var/db/freevrrpd/wizard_lock_lan
```

### Wizard Lock Held

If "lock held" but no wizard is running:

```bash
# Check for running processes
ps aux | grep -i wizard

# If none, lock file may be stale (shouldn't happen with flock)
rm /var/db/freevrrpd/wizard_lock_lan
```

### Finding Wizard-Created Config

```bash
# Find firewall rules and VRIDs created by wizard
grep -r "FreeVRRPd-" /conf/config.xml
```

### Logs

```bash
tail -f /var/log/system/latest.log | grep -i vrrp
```
