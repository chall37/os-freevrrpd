# FreeVRRPd OPNsense Plugin

## Project Overview
OPNsense plugin for FreeVRRPd (RFC 2338 VRRP). Creates virtual IPs that failover between routers using netgraph virtual interfaces (ngeth).

## Architecture

### Key Components
- **Model:** `src/opnsense/mvc/app/models/OPNsense/Freevrrpd/Freevrrpd.xml` - VRID definitions
- **Controllers:** `src/opnsense/mvc/app/controllers/OPNsense/Freevrrpd/Api/`
  - `SettingsController.php` - CRUD for VRIDs
  - `ServiceController.php` - start/stop/status
  - `WizardController.php` - VIP migration wizard with DHCP handling
- **Template:** `src/opnsense/service/templates/OPNsense/Freevrrpd/freevrrpd.conf` - generates /usr/local/etc/freevrrpd.conf
- **Plugin hook:** `src/etc/inc/plugins.inc.d/freevrrpd.inc` - interface discovery, firewall rules
- **Scripts:**
  - `cleanup.sh` - netgraph cleanup on stop/crash
  - `sync_interfaces.php` - creates OPNsense interface assignments for ngeth

### How VRRP Works Here
1. User creates VRID with VIP address via UI or wizard
2. Template generates freevrrpd.conf
3. freevrrpd creates ngeth0 (netgraph virtual interface) with VIP
4. sync_interfaces.php creates OPNsense interface assignment (opt_vrrpX)
5. Firewall rules added for ngeth traffic
6. DHCP: physical interface added to dnsmasq no_interface, ngeth serves DHCP with VIP as gateway

### DHCP Gateway Handling (Phase 6)
**Problem:** When wizard converts interface IP to VIP, DHCP would advertise the new physical IP as gateway instead of VIP.

**Solution:**
- `disableDhcpOnInterface()` adds interface to dnsmasq's `dhcp.no_interface`
- dnsmasq stops serving DHCP on physical interface
- ngeth (with VIP) serves DHCP, naturally advertising VIP as gateway
- `enableDhcpOnInterface()` reverses on teardown

**Caveat:** Only works with untagged dhcp-ranges. Interface-tagged ranges won't serve on ngeth.

## API Endpoints

### Wizard
- `POST /api/freevrrpd/wizard/convertToVip` - Convert interface IP to VIP
  - params: interface, newIp, newSubnet, vrid, priority, password
- `POST /api/freevrrpd/wizard/convertFromVip` - Remove VIP, restore interface
  - params: vridUuid, targetInterface
- `GET /api/freevrrpd/wizard/getInterfaces` - List interfaces with IPs
- `GET /api/freevrrpd/wizard/getVrids` - List configured VRIDs

### Settings
- Standard OPNsense CRUD: get/set/add/del for vrids

### Service
- start/stop/restart/status

## Testing

### Isolated Test Environment (Proxmox)
- Bridge: vmbr99 (isolated, no physical ports)
- Test container: CT 200 (Alpine, stopped)
- OPT1 on dev OPNsense: vtnet1 on vmbr99, 10.99.99.1/24

### Test Procedure
1. Start CT 200: `pct start 200`
2. Run wizard convertToVip on opt1
3. In container: `udhcpc -i eth0 -f -q`
4. Verify gateway is VIP (10.99.99.1), not new interface IP

## Common Issues

### tcsh on OPNsense
- No bash - avoid `2>&1`, complex redirects
- Use `/bin/sh -c "..."` for complex commands

### Netgraph Orphans
- If freevrrpd crashes, ngeth interfaces remain
- Run: `configctl freevrrpd cleanup`
- Or manually: `ngctl shutdown ngeth0:`

### DHCP Not Working After VIP Setup
- Check dnsmasq is listening: `sockstat -4l -p 67`
- Check no-dhcp-interface in /usr/local/etc/dnsmasq.conf
- Restart dnsmasq: `configctl dnsmasq restart`

## File Locations on OPNsense
- Config: /usr/local/etc/freevrrpd.conf
- Plugin: /usr/local/etc/inc/plugins.inc.d/freevrrpd.inc
- MVC: /usr/local/opnsense/mvc/app/.../Freevrrpd/
- Scripts: /usr/local/opnsense/scripts/OPNsense/Freevrrpd/
- Bundled pkg: /usr/local/share/freevrrpd/freevrrpd.pkg
