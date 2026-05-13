# MikroTik ↔ UISP Integration — Design Doc (v0.2)

**Status:** draft. Supersedes v0.1 (which targeted a generic internal API). The end goal is to manage MikroTik routers from inside Bradford Broadband's self-hosted UISP CRM, treating UISP as the system of record for customers/services and using a UISP plugin as the UI surface. Decisions still pending are flagged ⚠️.

## End-state architecture

```
                         (browser)
                            |
                            v
        +-----------------------------------------+
        |  UISP CRM UI                            |
        |  - Client / Service pages               |
        |  - MikroTik panel rendered via iframe   |
        |    plugin widget on Service page        |
        +-----------------------------------------+
                            |  HTTP (browser-side)
                            v
        +-----------------------------------------+
        |  UISP plugin: "bb-mikrotik"             |
        |  - Manifest + hook files                |
        |  - PHP public.php serves the iframe UI  |
        |  - Reads UISP plugin context (which     |
        |    Service/Client is on screen)         |
        +-----------------------------------------+
              |                          |
              | UISP CRM REST API        | HTTPS to API wrapper
              v                          v
        +------------+              +-----------------+
        |  UISP CRM  |              |  API wrapper    |
        |  Clients,  |              |  (PHP, lives    |
        |  Services, |              |   on the ACS    |
        |  custom    |              |   host or in    |
        |  attributes|              |   UISP host)    |
        +------------+              +--------+--------+
                                             |
                                             v  HTTP, NBI on 7557
                                    +--------+--------+
                                    |  GenieACS NBI   |
                                    +--------+--------+
                                             |
                                             v
                                    +--------+--------+
                                    |  MongoDB        |
                                    +-----------------+
```

The plugin is the only consumer in v1. Other internal systems can be added later by issuing them API keys for the wrapper — but we're not building for them up front; v1 ships to UISP.

---

## What changed from v0.1, and why

| v0.1 assumed | Actual answer (2026-05-12) | Implication |
|---|---|---|
| We'd build our own customer↔device mapping table | UISP CRM already owns customer/service data | Drop the `device_customer_map` table. Read mapping from UISP CRM. |
| The API would have many internal consumers | v1 consumer is a UISP plugin | Auth and audit surface shrink dramatically — plugin runs in trusted UISP context. |
| Internal systems would call the API directly | Techs work inside UISP UI | Build a plugin UI, not a generic REST consumer story. |
| Language: PHP or Node | UISP plugins are most naturally PHP (Ubiquiti's own example plugins are PHP), and the plugin sandbox supports PHP out of the box | Lock in PHP. |
| Customer↔device join key: serial number | Still: serial number, but stored as a UISP **custom attribute** on the Service (or Client) — not in our own table | Same join key, different home. |

v0.1 isn't deleted — it lives in git history. The customer↔device mapping reasoning and the GenieACS NBI call patterns from v0.1 still apply.

---

## UISP plugins — what we know

Confirmed from the UISP help center and the Ubiquiti-App/UCRM-plugins repo:

- Plugins are uploaded as ZIPs into UISP CRM (self-hosted UISP accepts custom plugins; UISP Cloud requires marketplace approval — not relevant here).
- A plugin is a directory with a `manifest.json`, a set of hook files (`hooks/install.php`, `hooks/configure.php`, etc.), optional `public.php` for an externally-accessible page, and optional `public/` static assets.
- **iframe widgets** are the integration mechanism: the manifest can register an iframe to appear at a defined position on a CRM page (e.g., on the Client detail page or Service detail page). The iframe URL points to the plugin's `public.php`, which receives signed parameters (client/service ID, signed plugin token) in the query string.
- Hooks fire on install/update/configure/enable/disable/remove — we use these to run migrations, register webhooks, etc.
- Plugins can call the UISP CRM API from inside their PHP code (auth via App Key).
- Plugins run inside UISP's containerized environment — we don't need to provision a separate web server for the plugin itself; UISP serves it.

What's still uncertain and worth verifying once the design is approved:
- Exact PHP version and available extensions in the current UISP plugin runtime.
- Whether the plugin can reach the ACS host directly (network reachability) or whether it has to proxy through an external endpoint. If the ACS is on a separate VM, the plugin needs to be allowed to talk to it.
- iframe widget position support on Service pages (vs. only Client pages) in current UISP — relevant because we want this on the Service (the MikroTik belongs to a Service, not directly to a Client).

---

## Prior art worth reviewing before building

- [`MadaMzandu/uisp-ros-plugin`](https://github.com/MadaMzandu/uisp-ros-plugin) — A UISP plugin for MikroTik integration. Different scope (focuses on RouterOS API for provisioning IPs/PPPoE, not TR-069 for CPE management), but the plugin scaffolding, manifest structure, and UISP API usage patterns are directly relevant. Read this before writing our own from scratch.
- [`Ubiquiti-App/UCRM-plugins`](https://github.com/Ubiquiti-App/UCRM-plugins) — Official example plugins. The `docs/manifest.md` and `docs/file-structure.md` are the canonical references for plugin structure.
- [`DiegoMax/uisp`](https://github.com/DiegoMax/uisp) — TypeScript client lib for UISP CRM API. Not directly useful (we're using PHP) but the type definitions are a quick way to understand the CRM API surface.
- [UISP CRM API on Apiary](https://unmscrm.docs.apiary.io/) — the documented endpoint surface.
- [`bile0026` GenieACS+MikroTik gist](https://gist.github.com/bile0026/bffca705b0cfa9833cedec662d9dfe17) — Independent confirmation of the TR-069 paths we're using.

Reviewing `MadaMzandu/uisp-ros-plugin` first is worth half a day before any code gets written here — it will tell us which plugin patterns work, which UISP API quirks bite, and whether parts of the scaffold can be reused.

---

## Where does the MikroTik serial live in UISP CRM?

This is the most important open question. Two plausible homes:

**Option A — Service custom attribute** (recommended).

UISP CRM lets us define custom attributes on Services. We define one: `mikrotik_serial` (string). Each Service that includes a MikroTik router gets the serial filled in.

- ✅ A customer can have multiple services (rare, but possible), each with its own MikroTik.
- ✅ Disconnecting a service naturally disconnects the device association.
- ✅ Clean place for techs to enter the serial during provisioning.
- ✅ Queryable via the CRM API.

**Option B — Client custom attribute.**

Define `mikrotik_serial` on the Client. Simpler, but doesn't model multi-service customers and is less semantically correct (the router belongs to the service, not the human).

**Decision UISP-1 (made):** Service custom attribute. Each Service that includes a MikroTik gets the serial filled in.

**Decision UISP-2 (made):** Backfill is manual entry or CSV bulk import. There's no automatic data path from existing systems. Techs populate the field on new Services going forward; existing ~1000 Services get a one-time CSV import via UISP CRM API (`PATCH /services/{id}` with the `attributes` field). The CSV format spec is a separate deliverable.

---

## Plugin scope — phased delivery

### Phase 1 — Status overlay (read-only)

When a tech opens a Service in UISP CRM, an iframe panel appears showing:
- MikroTik online/offline (based on last inform timestamp from GenieACS).
- Identity, model, RouterOS version, primary IP, uptime.
- WiFi SSIDs configured on the router (read from inventory).
- Link to the GenieACS device page for deep-dive.

Backend work:
- Plugin manifest registering the iframe on Service page.
- `public.php` reads the Service ID from the signed plugin params, queries UISP CRM API for the `mikrotik_serial` custom attribute, then queries GenieACS NBI for that device.
- Renders a small HTML panel.

This phase delivers visible value without any push operations and proves the integration plumbing works end-to-end.

### Phase 2 — Single-device push

Add buttons on the Phase 1 panel:
- **Force inform** — issues a connection request via NBI.
- **Set SSID** — modal that takes a new SSID and pushes via the `set-wifi` provision (which we still need to write).
- **Reset WiFi passphrase** — same pattern.
- **Reboot** — with a confirm modal.

Each button calls a small mutating endpoint on our PHP API wrapper, which writes an audit row to its local DB and then calls GenieACS NBI. The plugin is the only caller, so auth is a shared secret between plugin and wrapper.

### Phase 3 — Bulk and self-service

- A bulk-actions screen for techs (set SSID across N services matching a filter, with dry-run).
- Optionally: customer-facing self-service via UISP's client portal, if BB wants customers to change their own WiFi password.

**Decision UISP-3 (made):** Wrapper runs on the ACS host as a separate service (nginx + PHP-FPM), bound to a port reachable only from the UISP host. GenieACS NBI stays on 127.0.0.1. The plugin's only network dependency is outbound HTTPS to the wrapper. See "Decisions made" table for full rationale.

---

## API surface (revised)

If we go with Decision UISP-3 = (a), the wrapper exposes:

```
GET    /v1/devices/{serial}                Read state (online, identity, IPs, WiFi, etc.)
POST   /v1/devices/{serial}/inform         Force inform via connection request
POST   /v1/devices/{serial}/wifi           { ssid?: string, passphrase?: string }
POST   /v1/devices/{serial}/reboot         { confirm: true }
GET    /v1/audit?serial=…                  Audit log
```

No customer-facing endpoints — UISP CRM is the source of truth for customer↔serial, and the plugin reads that directly from the CRM API. The wrapper only knows about serials.

Auth is a single shared secret (HMAC-signed timestamp) between plugin and wrapper, not per-consumer API keys. We can re-introduce per-consumer keys in v1.1 if other internal systems become consumers.

Bulk endpoints come in Phase 3 with the same dry-run / cap pattern from v0.1.

---

## GenieACS provisions needed for push

Phase 2 needs three GenieACS provisions, parallel to the existing `bootstrap`:

| Provision | Purpose | Inputs |
|---|---|---|
| `set-wifi-ssid` | Push SSID to a single device | `ssid` |
| `set-wifi-passphrase` | Push passphrase to a single device | `passphrase` |
| `reboot-device` | Issue a reboot via TR-069 | none |

These get authored once parameter discovery confirms the exact paths. They live in `provisions/` next to `bootstrap.js`.

---

## Decisions made (2026-05-12)

| # | Decision | Resolution |
|---|---|---|
| UISP-1 | Where does `mikrotik_serial` live? | **Service custom attribute.** Define it in UISP CRM as a custom attribute on Services. Each Service that includes a MikroTik gets the serial filled in. |
| UISP-2 | Backfill strategy | **Manual entry or CSV import.** No automatic data path exists today. Techs will enter serials on new Services; existing Services get a one-time CSV bulk import via the UISP CRM API. CSV format spec is a follow-up deliverable. |
| UISP-3 | Where does the API wrapper run? | **On the ACS host, as a separate service.** Rationale: GenieACS NBI has no auth, so embedding the wrapper inside the plugin would force NBI to be exposed beyond localhost or require a private-network tunnel. Wrapper-on-ACS keeps NBI bound to 127.0.0.1, keeps TR-181 path knowledge out of the plugin (RouterOS path changes don't force plugin redeploy), and leaves room for future internal consumers. UISP host needs outbound HTTPS to the wrapper only. |
| UISP-4 | Phase 1 scope | **Read-only status overlay.** Push actions deferred to Phase 2. |

Carry-overs from v0.1 still pending:
- ⚠️ Existing PHP framework standard at BB? (Affects the wrapper code style — Laravel / Slim / Symfony / plain.)
- ⚠️ Existing DB engine for the wrapper's audit log? (Mongo is already on the ACS host but probably the wrong place for application audit data — likely better to add MariaDB/Postgres alongside.)
- ⚠️ Self-service for customers via UISP client portal? Defer to Phase 3 unless flagged sooner.

---

## Next concrete step

Before any code: spend a half-day on `MadaMzandu/uisp-ros-plugin` and the Ubiquiti-App example plugins. Confirm the iframe-on-Service-page mechanism works in the current UISP version, confirm the PHP runtime available to plugins, and decide UISP-3 based on what's actually possible inside the plugin sandbox. That research alone will likely close Decisions UISP-3 and UISP-4 and de-risk most of Phase 1.
