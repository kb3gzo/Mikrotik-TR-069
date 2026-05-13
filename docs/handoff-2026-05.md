# GenieACS / MikroTik TR-069 Project Handoff

Handoff document imported from prior ChatGPT chat into the new project repo on 2026-05-09. Captures the state of the deployment after initial setup, debugging, and getting routers reporting in.

## 1. Summary

Built a TR-069 ACS for managing 1000+ MikroTik routers deployed at customer homes as WiFi APs. Chose GenieACS deployed via Docker Compose on Ubuntu 22.04 under Proxmox, with MongoDB and Nginx. Worked through Proxmox LXC/Docker permission issues, Nginx upstream mismatches, and GenieACS startup `EACCES` errors. By the end, routers were successfully posting to TR-069, the GenieACS web GUI was reachable, and devices were visible in the GUI. Final unresolved topic: devices appear but parameter data isn't auto-populating, so a bootstrap provision was proposed to request useful MikroTik parameters on initial connection.

## 2. Goals & Constraints

**Primary goal:** TR-069-based management for 1000+ MikroTik routers used as customer WiFi access points. Eventually able to monitor router/WiFi/Ethernet health, see devices in a searchable web GUI, push config (SSID/password), and expose an API to other internal software.

**Architecture chosen:**
- GenieACS as the ACS
- MongoDB as the GenieACS database
- Nginx as reverse proxy
- Docker Compose for deployment
- Ubuntu 22.04 container/VM on Proxmox

**Constraints / preferences:**
- MikroTik CPE/home routers; TR-069 client installed but initially not configured
- Web GUI must list all routers, searchable
- API access desired later
- Production-suitable for 1000+ routers
- Aaron prefers practical commands and configs that can be run directly
- Eventually want MikroTik router identity visible as a column (not as a forced replacement of GenieACS DeviceID)
- Current Nginx is HTTP only: GUI on 80, CWMP on 7547

## 3. Key Facts About User Setup

**Deployment environment:**
- Platform: Proxmox
- OS: Ubuntu 22.04
- Initial target: Ubuntu 22.04 LXC on Proxmox (production target is a VM)
- ACS install dir: `/opt/genieacs`

**Active stack (single-container GenieACS):**
- `mongo` — `mongo:7`, container `genieacs-mongo`, `mongod --auth`, volume `./mongo:/data/db`
- `genieacs` — `drumsergio/genieacs:1.2.16.0`, container `genieacs`, internal ports 3000/7547/7557/7567
- `nginx` — `nginx:stable`, container `genieacs-nginx`, host ports 80/443/7547

**GenieACS internal ports:**
- 3000 — Web UI
- 7547 — TR-069 / CWMP
- 7557 — NBI / API
- 7567 — File server

**Working observed HTTP behavior** (after permissions fix):
- `curl -I http://127.0.0.1/` → `HTTP/1.1 200 OK`, `Server: nginx/1.30.0`, `GenieACS-Version: 1.2.16+26033038e9`
- `curl -I http://127.0.0.1:7547/` → `HTTP/1.1 405 Method Not Allowed`, `Allow: POST` (correct — CWMP expects POST, not HEAD)

**Routers confirmed reaching ACS** (from nginx access log, 2026-04-30):
```
10.0.30.134       "POST / HTTP/1.1" 200 524 "-" "RouterOS 7.22.2"
204.16.44.141     "POST / HTTP/1.1" 200 524 "-" "RouterOS 7.20.6"
23.145.224.65     "POST / HTTP/1.1" 200 524 "-" "MikroTik"
66.245.160.48     "POST / HTTP/1.1" 200 524 "-" "RouterOS 7.20.4"
```

**RouterOS versions in fleet:** 7.20.4, 7.20.6, 7.22.2 (some clients identify as just "MikroTik").

**MikroTik TR-069 client config:**
```
/tr069-client set enabled=yes acs-url="http://YOUR_SERVER_IP:7547/"
/tr069-client set enabled=yes acs-url="http://ACS_SERVER_IP:7547/" periodic-inform-enabled=yes periodic-inform-interval=60
/tr069-client inform
```

**Identity parameter of interest:**
```
Device.DeviceInfo.X_MIKROTIK_SystemIdentity
```

**Default GenieACS DeviceID seen** (URL-encoded "hAP ac²"):
```
E48D8C-hAP%20ac%C2%B2-CDFC0D769ED0
```

**Nginx upstream-failure root cause** (now fixed): A debug nginx config referenced multi-container service names (`genieacs-ui`, `genieacs-cwmp`) but the active Compose file defined a single `genieacs` service. Fix was to point upstreams back to `genieacs:3000` / `genieacs:7547`.

```
genieacs-nginx  | nginx: [emerg] host not found in upstream "genieacs-ui" in /etc/nginx/conf.d/genieacs.conf:6
```

## 4. Decisions Made

1. **Use GenieACS as the ACS platform** — open source, widely used by ISPs, built-in web UI, has NBI for later API integration. Building from scratch was not recommended for phase 1.
2. **Deploy with Docker Compose** — reproducible, separable, easy to maintain.
3. **Use MongoDB 7** — GenieACS dependency. Persistent storage at `/opt/genieacs/mongo`.
4. **Use Nginx as reverse proxy** — clean HTTP/HTTPS endpoints; access logs help verify routers are posting.
5. **Start with HTTP while debugging** — port 80 for GUI, 7547 for TR-069. TLS comes later.
6. **Keep the single-container GenieACS image** — multi-container split (`genieacs-cwmp` etc.) was proposed but not deployed. Don't switch until current stack is stable + backed up.
7. **Fix LXC/Docker permissions rather than rebuild immediately** — VM is the better long-term answer but troubleshooting continued in LXC. Fixed bind-mount ownership and (if needed) ran the GenieACS container as root temporarily.
8. **Don't override GenieACS DeviceID directly** — `ui.device.displayName` attempt broke the device page (showed "Error"). Not worth fighting the built-in DeviceID at this stage.
9. **Add MikroTik identity as a separate device-list column** — preserves stable GenieACS DeviceID while adding a human-readable identity column. Use `Admin → Config → Edit index page` (YAML form), not `ui.device.columns` (JSON form errored).
10. **Add a bootstrap provision** — TR-069 doesn't push the full parameter tree; the ACS must request parameters. Bootstrap on `0 BOOTSTRAP` event to request inventory.

## 5. Open Questions / Unfinished Work

**Q1 — Production: Proxmox LXC or VM?** VM recommended. LXC errors encountered:
```
open sysctl net.ipv4.ip_unprivileged_port_start file: reopen fd 8: permission denied
spawnerr: unknown error making dispatchers for 'genieacs-cwmp': EACCES
spawnerr: unknown error making dispatchers for 'genieacs-fs': EACCES
spawnerr: unknown error making dispatchers for 'genieacs-nbi': EACCES
spawnerr: unknown error making dispatchers for 'genieacs-ui': EACCES
```

**Q2 — What exact MikroTik parameter tree is exposed?** May be under `Device.*` or `InternetGatewayDevice.*` depending on RouterOS version. Need to run `GetParameterNames` on a test router to confirm before finalizing the bootstrap script.

**Q3 — Device list/index page config syntax.** Test the proposed YAML in `Admin → Config → Edit index page`:
```yaml
- label: "'Identity'"
  parameter: Device.DeviceInfo.X_MIKROTIK_SystemIdentity
```

**Q4 — Should WiFi passwords be pulled/stored?** Bootstrap proposes `Device.WiFi.AccessPoint.*.Security.KeyPassphrase`. Storing customer WiFi passwords in MongoDB has security implications. Decide: pull/store, push-only, encrypt/restrict, or avoid entirely.

**Q5 — API layer design.** Need: auth strategy, role/authorization, wrapper design (PHP / Node / Python — PHP fits Aaron's existing skill base), customer/device mapping schema, integration with existing provisioning systems.

**Q6 — Production hardening.** TLS / Let's Encrypt; GUI auth; restrict GUI/API to admin IPs; firewall; MongoDB backups; monitoring; log rotation; upgrade strategy; ACS DNS validation; rate-limiting / inform-interval strategy at 1000+ routers.

**Q7 — Multi-container vs single-container GenieACS.** Current is single-container. Cleaner production path may be official GenieACS containers split per process. Switch only after current stack is stable + backed up.

## 6. Files & Artifacts Produced

The original handoff included full file contents for: initial `docker-compose.yml`, `.env` generation, original HTTPS nginx config, install script, multi-container compose alternative, simplified nginx debug configs, MongoDB and bind-mount permissions fixes, tcpdump/diagnostic commands, virtual parameter / display-name attempts (abandoned), the bootstrap provision, the bootstrap preset, the SSID/password provision, and an example NBI API task.

The currently-deployed working configs are mirrored into this repo:
- `compose/docker-compose.yml` — active single-container stack
- `nginx/conf.d/genieacs.conf` — active HTTP-only nginx config
- `scripts/install-genieacs.sh` — bare-host installer (was used to bootstrap)
- `provisions/bootstrap.js` — proposed but not yet deployed
- `presets/initial-bootstrap.md` — proposed but not yet deployed
- `ui-config/index-page.yaml` — proposed but not yet deployed

Everything proposed-but-not-yet-deployed needs validation against an actual test router's parameter tree before going into production.

## 7. Useful Links

- GenieACS install guide: https://docs.genieacs.com/en/latest/installation-guide.html
- GenieACS env vars: https://docs.genieacs.com/en/latest/environment-variables.html
- Forum — custom writeable column: https://forum.genieacs.com/t/custom-writeable-column/3148

## 8. Recommended Next Steps (priority order)

1. Confirm current working baseline (`docker compose ps`, log spot-check, `curl` sanity) and back up `/opt/genieacs`.
2. Verify exact MikroTik parameter tree via `GetParameterNames` on a test device.
3. Add `bootstrap` provision (request SerialNumber, ModelName, SoftwareVersion, identity, IPs, WiFi SSIDs, ethernet status, uptime).
4. Attach `bootstrap` provision to `initial-bootstrap` preset on `0 BOOTSTRAP` event.
5. Add Identity column to Devices index page via YAML.
6. Avoid changing `ui.device.displayName` until syntax/reset is verified.
7. Reconcile Mongo credentials (`.env` vs running container) before more breaking changes.
8. Add TLS + production hardening; migrate to VM.
9. Build API integration layer — likely PHP given Aaron's prior provisioning web app experience.
