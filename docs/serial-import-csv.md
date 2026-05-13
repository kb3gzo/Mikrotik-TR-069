# Serial backfill — CSV format and import procedure

One-time bulk import of `mikrotik_serial` onto existing UISP CRM Services. Run separately for each of Bradford Broadband's two UISP instances (V1.75 and V2.4.155). New customers going forward get serials entered manually at provisioning time — this CSV path is only for the existing ~1000-router backfill.

## Prerequisites

Before running the import:

1. **Create the custom attribute in UISP CRM.** Once per UISP instance.

   Navigate: **System → Settings → Custom Attributes** (UISP V2.4.155) / **Settings → Custom Attributes** (UISP V1.75 — confirm exact path on the older instance).

   Add:
   - **Type:** Service
   - **Name:** `MikroTik Serial`
   - **Key:** `mikrotik_serial` (this is what the API uses — it's case-sensitive and must match the CSV)
   - **Attribute Type:** String
   - **Required:** No (we don't want this to break existing Service editing)

2. **Get an App Key from UISP CRM.** Once per UISP instance.

   Navigate: **System → Security → App Keys → Add App Key**

   Permissions: Read + Write. Save the resulting key — it's shown only once. Store it as an env var when running the importer, not on disk in this repo.

3. **Confirm UISP CRM API base URL** for each instance:

   - UISP V1.75: `https://<v1-host>/crm/api/v1.0`
   - UISP V2.4.155: `https://<v2-host>/crm/api/v1.0`

   The `/crm/api/v1.0` path has been stable across UISP versions per the UISP help center docs.

## CSV format

UTF-8, comma-delimited, with a header row. Columns:

| Column | Required | Description |
|---|---|---|
| `service_id` | Yes (one of `service_id` or `client_id+service_label` required) | UISP CRM numeric Service ID. If you have this from a Services export, use it — fewest lookups. |
| `client_id` | No | UISP CRM Client ID. Used when `service_id` is blank — combined with `service_label` to find the Service. |
| `service_label` | No | Service name / label as it appears in UISP. Used with `client_id` when `service_id` is blank. Must match exactly. |
| `mikrotik_serial` | Yes | MikroTik serial number as printed on the router and reported in `Device.DeviceInfo.SerialNumber`. |
| `notes` | No | Free-text notes — written to the importer's log, NOT to UISP. Useful for "verified by tech XYZ" records. |

The importer prefers `service_id`. If absent, it falls back to looking up by `client_id` + `service_label`.

### Sample row

```csv
service_id,client_id,service_label,mikrotik_serial,notes
4172,,,HD7081ABCD,Primary residential
,2031,Business Fiber 100/100,XY9023WXYZ,Confirmed by JS 2026-05-11
```

A full sample file is at [`scripts/sample-serials.csv`](../scripts/sample-serials.csv).

## How to populate the CSV

Where the serials come from is the hard part — there's no automated path from GenieACS to UISP customer. Options Aaron can pick from:

1. **Tech field-walk.** Have techs physically read the serial off each router on their next visit. Slow but accurate.
2. **Existing records.** If BB has a "shipped this serial to this account" record from when routers were originally deployed, dump that to CSV. Most accurate if it exists.
3. **Network reconnaissance.** For each Service with a known WAN IP, look up the device in GenieACS by `Device.IP.Interface.*.IPv4Address.*.IPAddress` and pull `Device.DeviceInfo.SerialNumber`. Fast but only works if (a) GenieACS has informed for that device and (b) the WAN IP is recorded on the Service in UISP. Could be scripted as a separate pre-import step.
4. **Pairing flow.** Push a temporary RouterOS config that writes the UISP Service ID into `/system identity`, then read it back from GenieACS once routers inform. Requires a touch on every router; bigger lift.

Most realistic plan is a mix: option 3 for everything where WAN IP is known and matches GenieACS, then option 1/2 for the rest.

## Running the import

Always run with `--dry-run` first to validate the file and confirm matches.

```bash
# Dry run against UISP V2.4.155
UISP_BASE_URL="https://uisp.example.com/crm/api/v1.0" \
UISP_APP_KEY="…" \
python scripts/import-serials.py --csv path/to/serials.csv --dry-run

# Apply
UISP_BASE_URL="https://uisp.example.com/crm/api/v1.0" \
UISP_APP_KEY="…" \
python scripts/import-serials.py --csv path/to/serials.csv --apply
```

The importer writes a result log to `./import-serials-<timestamp>.log` with one line per row: `OK service_id=4172`, `SKIP reason=…`, `ERR service_id=… message=…`. Inspect this before re-running on errors.

## What the importer does, exactly

For each CSV row:

1. Validates `mikrotik_serial` is non-empty and looks plausible (alphanumeric, 6–32 chars). Rejects rows that don't.
2. Resolves the Service: if `service_id` is set, uses it; otherwise queries `GET /clients/{client_id}/services` and finds the one whose label matches `service_label` exactly.
3. Reads the Service's existing `attributes` array via `GET /services/{id}`.
4. If `mikrotik_serial` is already set on the Service:
   - If it matches the CSV value → SKIP (no change).
   - If it differs → ERR by default (refuses to overwrite). Pass `--allow-overwrite` to update anyway.
5. Otherwise, PATCHes the Service to add the attribute via `PATCH /services/{id}` with body:
   ```json
   { "attributes": [ { "key": "mikrotik_serial", "value": "HD7081ABCD" } ] }
   ```
   (Existing attributes are preserved — the importer reads them first and includes them in the PATCH body if the UISP API replaces rather than merges. Behavior is asserted in the importer's tests against a real instance.)
6. On success, logs `OK service_id=N`.

The importer is idempotent for unchanged rows — safe to re-run.

## Operational notes

- Each UISP instance has its own list of customers. Don't run the same CSV against both unless you've verified service IDs exist in both (they probably don't).
- The custom attribute Key `mikrotik_serial` is what's stored in UISP and what the plugin reads — DO NOT rename it after data is in. If you must rename, write a migration.
- The importer is one-shot, not a sync. If a serial changes (router swap), update via tech process or re-run on just that row with `--allow-overwrite`.
