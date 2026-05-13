# GenieACS provisions

Each `.js` file is the body of a single GenieACS provision. Create one in **Admin → Provisions → New** for each, with the file's name (minus `.js`) as the provision name. The bootstrap one is bound via the `initial-bootstrap` preset (see `../presets/initial-bootstrap.md`); the others are invoked on-demand by the API wrapper.

| File | Purpose | Triggered by |
|---|---|---|
| `bootstrap.js` | Pull full inventory parameters on first contact (canonical) | `initial-bootstrap` preset on `0 BOOTSTRAP` event |
| `bootstrap-conservative.js` | Same as bootstrap, no WiFi passphrase | NOT in use — kept as policy reference |
| `set-wifi-ssid.js` | Push SSID to a single device | API wrapper → `POST /v1/devices/{serial}/wifi` (ssid only) |
| `set-wifi-passphrase.js` | Push WPA passphrase to a single device | API wrapper → `POST /v1/devices/{serial}/wifi` (passphrase only) |
| `set-wifi.js` | Push SSID + passphrase together | API wrapper → `POST /v1/devices/{serial}/wifi` (both) |
| `reboot-device.js` | Reboot via TR-069 | API wrapper → `POST /v1/devices/{serial}/reboot` |

## Status

- `bootstrap.js` and `bootstrap-conservative.js` use the `Device.*` (TR-181) path tree. Run the parameter discovery runbook (`../docs/parameter-discovery-runbook.md`) on at least one router per RouterOS version before trusting them in production. If the fleet exposes `InternetGatewayDevice.*` instead, add a fallback branch.
- `set-wifi-*.js` assume a single SSID at index 1. Extend if MikroTiks split 2.4GHz / 5GHz across separate SSID entries.
- `reboot-device.js` uses `Device.Reboot` (the TR-181 standard writeable). May need to swap to an `X_MIKROTIK_*` reboot path or to GenieACS's built-in `reboot` task type if the standard path isn't exposed.

## Why named provisions instead of direct setParameterValues?

Per the design doc (`../docs/api-design.md` → "How it talks to GenieACS"), the API wrapper only ever calls named provisions, never raw `setParameterValues`. This:

1. Keeps TR-181 path knowledge in the provision (one place to update if RouterOS changes paths).
2. Gives us a versioned change point — bumping a provision is more visible than changing wrapper code.
3. Lets a provision do per-device branching (e.g., "if hAP ac², use path A; else use path B") without the wrapper needing to know.
