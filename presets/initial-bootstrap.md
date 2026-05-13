# Preset: initial-bootstrap

GenieACS preset that fires the `bootstrap` provision on the BOOTSTRAP event so every router auto-populates inventory parameters on first contact.

## Create in the GenieACS UI

Navigate to **Admin → Presets → New Preset** and fill in:

| Field | Value | Notes |
|---|---|---|
| Name | `initial-bootstrap` | Anything; just an identifier. |
| Channel | `bootstrap` | Channel name — used to group related provisions. Doesn't have to match the provision name; matching keeps it readable. |
| Weight | `0` | Default. Lower runs first if multiple presets match. |
| Precondition | (leave empty) | We want this to apply to every device. |
| Events | `0 BOOTSTRAP` | The `0 ` prefix is GenieACS's required event-code syntax. Fires on the very first inform from a new device. |
| Provisions | `bootstrap` | Name must match exactly the Provision you created from `provisions/bootstrap.js` (or `bootstrap-conservative.js`). |

Click **Save**.

---

## What "BOOTSTRAP event" means

A MikroTik fires a BOOTSTRAP inform when:
- It's the very first time it has contacted this ACS, OR
- Its identity (OUI/serial) changes, OR
- The device is reset to factory and re-pairs.

In other words: **it does NOT fire on every periodic inform.** Routers we've already seen won't re-bootstrap automatically — we have to either delete them from GenieACS and let them re-register, or trigger the provision manually (see below).

---

## Re-running bootstrap on already-known devices

Two options for routers that informed before this preset existed:

### Option A — Delete the device, then reboot the router

In GenieACS UI:
1. Open the device.
2. **Delete** at the top right.
3. On the MikroTik:
   ```
   /system reboot
   ```
   or just force an inform after waiting briefly:
   ```
   /tr069-client inform
   ```

The next inform will be a BOOTSTRAP, the preset will match, and the bootstrap provision runs.

### Option B — Run the provision manually per device (no reboot)

In GenieACS UI on each device:
1. **Show all** parameters (so you can see the tree update).
2. **Tasks** → **Add Task** → **provision** → choose `bootstrap` → **Commit**.
3. On the MikroTik (optional, speeds it up):
   ```
   /tr069-client inform
   ```

Slower for thousands of devices but doesn't disturb the router.

### Option C — Bulk via NBI API (for the full fleet)

When you're ready to push this to all 1000+ existing devices, query the NBI for all device IDs and POST a `provision` task to each:

```
# Pseudocode — flesh out into a small script when ready
for id in $(curl -s 'http://127.0.0.1:7557/devices/?projection=_id' | jq -r '.[]._id'); do
  curl -X POST "http://127.0.0.1:7557/devices/$(jq -rn --arg s "$id" '$s|@uri')/tasks?connection_request" \
    -H 'Content-Type: application/json' \
    -d '{"name":"provision","provision":"bootstrap","provisionArgs":[]}'
done
```

(Don't run this until parameter discovery is done and the bootstrap script is validated against at least one router from each RouterOS version in the fleet.)

---

## Verification

After saving the preset and triggering it on one device:
1. Wait for the next inform (or force one).
2. Refresh the device page in the GenieACS UI.
3. The parameter tree on the right should now show populated values for `Device.DeviceInfo.*`, `Device.IP.Interface.*`, `Device.WiFi.*`, `Device.Ethernet.Interface.*`.
4. If only a subset populates, run `docs/parameter-discovery-runbook.md` to see what the device actually exposes and adjust `provisions/bootstrap.js` accordingly.
