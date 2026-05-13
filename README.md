# Bradford Broadband — GenieACS / MikroTik TR-069

TR-069 ACS for managing 1000+ MikroTik routers deployed at customer homes as WiFi access points. **End goal:** integrate this fleet into the existing self-hosted UISP CRM so techs can manage MikroTiks directly from the same UI they already use for the Ubiquiti gear. GenieACS is the management engine; UISP is the surface. See `docs/api-design.md` for the integration architecture.

## Status (2026-05-12)

- **Stack:** GenieACS 1.2.16 + MongoDB 7 + Nginx, single-container GenieACS deployment via Docker Compose.
- **Host:** Ubuntu 22.04 on Proxmox (LXC currently; production target is a VM).
- **ACS hostname:** `acs.bradfordbroadband.com`
- **Install dir on server:** `/opt/genieacs`
- **What works:** Routers reach CWMP on port 7547, devices appear in the GenieACS web GUI, web UI reachable on port 80.
- **What's missing:** Parameter data isn't auto-populating on inform — bootstrap provision not yet in place.

See `docs/handoff-2026-05.md` for the full prior-chat handoff with all rationale, decisions, debugging history, and code snippets.

## Layout

```
Mikrotik TR-069/
├── README.md                                        — this file
├── docs/
│   ├── handoff-2026-05.md                           — full prior-chat handoff
│   ├── parameter-discovery-runbook.md               — step-by-step to verify MikroTik paths
│   ├── api-design.md                                — UISP plugin + wrapper architecture (v0.2)
│   └── serial-import-csv.md                         — CSV format + procedure for serial backfill
├── compose/
│   └── docker-compose.yml                           — active single-container stack
├── nginx/conf.d/
│   └── genieacs.conf                                — active HTTP-only nginx config
├── scripts/
│   ├── preflight.sh                                 — baseline snapshot + /opt/genieacs backup
│   ├── import-serials.py                            — CSV → UISP CRM serial backfill (V1.75 + V2.4.155)
│   └── sample-serials.csv                           — example input for the importer
├── provisions/
│   ├── README.md                                    — index of provisions + status notes
│   ├── bootstrap.js                                 — full inventory (incl. WiFi passphrase) — canonical
│   ├── bootstrap-conservative.js                    — inventory without passphrase — reference only
│   ├── set-wifi-ssid.js                             — Phase 2: push SSID
│   ├── set-wifi-passphrase.js                       — Phase 2: push WPA passphrase
│   ├── set-wifi.js                                  — Phase 2: push SSID + passphrase together
│   └── reboot-device.js                             — Phase 2: reboot via TR-069
├── presets/
│   └── initial-bootstrap.md                         — preset config + how to re-trigger
├── ui-config/
│   └── index-page.yaml                              — Devices index page columns (Identity, Model, etc.)
├── plugin/                                          — bb-mikrotik UISP plugin (SCAFFOLD)
│   ├── README.md                                    — what it does + what still needs verification
│   ├── manifest.json                                — UCRM/UISP plugin manifest
│   ├── public.php                                   — iframe content on Service page (HMAC-signs to wrapper)
│   ├── hooks/install.php                            — creates the `mikrotik_serial` custom attribute
│   └── data/config.json.example                     — config template (NOT committed with real secrets)
└── api/                                             — bb-mikrotik API wrapper (PHP / Slim 4)
    ├── README.md                                    — install, deploy, HMAC scheme
    ├── composer.json
    ├── .env.example
    ├── public/index.php                             — Slim entrypoint
    ├── src/                                         — App, Config, Auth, GenieAcs, Audit, Controllers
    ├── db/migrations/001_create_audit.sql           — MariaDB audit table
    └── deploy/
        ├── nginx-wrapper.conf                       — nginx server block (port 8443)
        └── php-fpm-pool.conf                        — dedicated php-fpm pool
```

## Open work (priority order)

1. **Take a baseline + backup before changing anything.** Run `scripts/preflight.sh` on the ACS server.
2. **Verify the actual MikroTik parameter tree** on at least one router per RouterOS version in the fleet. Follow `docs/parameter-discovery-runbook.md`.
3. **Add the bootstrap provision + preset** so devices auto-populate inventory on first contact:
   - Provision script: `provisions/bootstrap.js` (canonical — pulls full inventory including WiFi passphrase).
   - Preset config: `presets/initial-bootstrap.md` (Channel: `bootstrap`, Events: `0 BOOTSTRAP`).
   - `provisions/bootstrap-conservative.js` is kept as a reference for the alternative policy (no passphrase) but is NOT what we're using.
4. **Add Identity column to the Devices tab.** Paste `ui-config/index-page.yaml` into Admin → Config → Edit index page.
5. **Reconcile `.env` Mongo credentials** vs the running `genieacs-mongo` container (mongosh auth failed last attempt — preflight will surface the divergence).
6. **Production hardening:** real TLS cert, restrict GUI/API to admin IPs, MongoDB backups, log rotation, monitoring. Note: since we're storing customer WiFi passphrases in Mongo, restricting NBI/UI access and securing Mongo backups is now load-bearing for customer data protection, not just operational hygiene.
7. **Migrate from LXC to VM** for production.
8. **Build the UISP plugin + API wrapper.** Design v0.2 in `docs/api-design.md` targets a UISP plugin (iframe on Service page) backed by a small PHP API wrapper over GenieACS NBI. Phase 1 is read-only status overlay; Phase 2 adds push (force inform, set SSID/passphrase, reboot); Phase 3 is bulk + optional customer self-service.
   - **API wrapper:** Slim 4 + Guzzle + MariaDB. Phase 1 GET endpoint (`/v1/devices/{serial}`) is implemented; Phase 2 endpoints (force inform, set wifi, reboot) are wired up but stubbed at HTTP 501 until parameter discovery confirms paths. Audit logging works in stubs too. See `api/README.md` for install + HMAC scheme.
   - **Phase 2 GenieACS provisions** (`provisions/set-wifi-ssid.js`, `set-wifi-passphrase.js`, `set-wifi.js`, `reboot-device.js`) are written. Need parameter-discovery validation before deployment.
   - **Plugin scaffold** lives in `plugin/` — NOT yet installable, needs verification against `MadaMzandu/uisp-ros-plugin` and the Ubiquiti-App reference plugins on both UISP V1.75 and V2.4.155. The HMAC-signing client and rendering are done.
   - **Serial-number backfill:** `docs/serial-import-csv.md` + `scripts/import-serials.py`. Start populating the spreadsheet now — the importer runs once per UISP instance via `--dry-run` then `--apply`.

## Hard-won lessons

- **Don't touch `ui.device.displayName`** — broke the device page (showed "Error"). Use a separate Identity column instead.
- **Don't fight the built-in DeviceID** — it's derived from OUI/model/serial. Add the MikroTik identity as a column instead.
- **Single-container vs multi-container:** The active deployment is single-container (`drumsergio/genieacs:1.2.16.0`). Nginx must proxy to `genieacs:3000` and `genieacs:7547`, NOT to `genieacs-ui` / `genieacs-cwmp` (those don't exist in this stack).
- **LXC + Docker = pain.** Caused sysctl and EACCES headaches on bind mounts. VM is the production answer.
