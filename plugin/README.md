# bb-mikrotik — UISP CRM plugin

UISP CRM plugin that renders a MikroTik status panel on the Service detail page. Reads `mikrotik_serial` from the Service's custom attributes, queries the API wrapper on the ACS host for current state, and displays it.

> **Status: SCAFFOLD ONLY.** This directory is a starting point sketched from the Ubiquiti-App/UCRM-plugins reference docs and the MadaMzandu/uisp-ros-plugin example. Before installing on either UISP instance (V1.75 or V2.4.155), the scaffolding needs to be verified against:
>
> - The official manifest spec at https://github.com/Ubiquiti-App/UCRM-plugins/blob/master/docs/manifest.md (esp. the `displayName` / `version` / `min`/`max UCRM/UISP version` fields)
> - The plugin file structure at https://github.com/Ubiquiti-App/UCRM-plugins/blob/master/docs/file-structure.md
> - `MadaMzandu/uisp-ros-plugin` to see how a real MikroTik-targeted plugin handles UISP API auth, instance configuration, and the iframe widget on Service pages
> - **Both UISP versions** Aaron runs in production (V1.75 and V2.4.155) — small differences in the supported iframe widget positions and manifest schema are likely

Once verified, this README should be updated with concrete install / package / deploy instructions.

## Files

```
plugin/
├── README.md                       — this file
├── manifest.json                   — plugin manifest (UCRM/UISP plugin spec)
├── public.php                      — the iframe content rendered on the Service page
├── hooks/
│   └── install.php                 — runs once on install; creates the custom attribute if missing
└── data/
    └── config.json.example         — config template (wrapper URL, shared secret, etc.)
```

## What it does, in order

1. UISP CRM renders an iframe on the Service detail page pointing to this plugin's `public.php`.
2. `public.php` validates the signed plugin params (UISP signs query params with the plugin's secret).
3. It reads the Service ID from the params.
4. It calls the UISP CRM API (`GET /services/{id}`) to read the `mikrotik_serial` custom attribute.
5. It calls the API wrapper on the ACS host (`GET /v1/devices/{serial}`) for current state.
6. It renders an HTML panel: online/offline, identity, model, RouterOS version, primary IP, uptime, configured SSIDs, plus a link to the GenieACS device page.

## Configuration

On install, UISP CRM presents a configuration form (defined in `manifest.json` → `configuration`). The admin fills in:

- **API wrapper URL** — e.g. `https://acs.bradfordbroadband.com:8443/v1`
- **API wrapper shared secret** — HMAC secret used to sign requests from this plugin to the wrapper
- **GenieACS UI base URL** — used to build the "Open in GenieACS" link

Values are stored encrypted by UISP and read via the standard plugin config mechanism. The `data/config.json.example` file shows the shape.

## Deployment

Each of Aaron's two UISP instances is independent — install the plugin on each one separately, with its own config (each instance points at the same API wrapper but uses its own UISP App Key when querying its own CRM).

To package:

```bash
cd plugin/
zip -r bb-mikrotik.zip . -x README.md
```

Then in UISP CRM: **System → Plugins → Add Plugin → upload zip → install → fill config → enable**.

## Open questions

- ⚠️ Does UISP V1.75 support iframe widgets at the Service-page position we want? Confirm against MadaMzandu prior art or by experiment on a non-production V1.75 instance.
- ⚠️ Does the manifest `minimumUcrmVersion` / `minimumUispVersion` field syntax differ between V1.75 and V2.4.155? Or can we ship one manifest covering both? May need two zip builds.
- ⚠️ How signed plugin params are passed in V1.75 — older UCRM versions used a different param-signing scheme.
