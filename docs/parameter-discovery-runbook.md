# MikroTik TR-069 Parameter Discovery Runbook

**Goal:** Confirm what TR-069 parameters our MikroTik routers actually expose, so the bootstrap provision uses real paths instead of guessed ones.

**Why this matters:** TR-069 doesn't push the full parameter tree — the ACS has to ask. The handoff doc lists *likely* paths (`Device.DeviceInfo.X_MIKROTIK_SystemIdentity` etc.) but the actual paths vary per RouterOS version. Get this wrong and the bootstrap provision will silently fail to populate fields.

We have at least three RouterOS versions in the fleet (7.20.4, 7.20.6, 7.22.2). Run discovery on **one of each** before trusting the bootstrap script in production.

---

## Pick a test router

Use one router you can reboot without customer impact. Note its DeviceID from the GenieACS Devices tab — looks like `E48D8C-hAP%20ac%C2%B2-CDFC0D769ED0`.

If possible, pick one device per RouterOS version to compare. Note the version on each MikroTik with:

```
/system resource print
```

---

## Step 1 — Try `Device.` first

In GenieACS UI:

1. Open the device.
2. **Tasks** → **Add Task** → **getParameterNames**.
3. Parameter path: `Device.`
4. Next level only: **unchecked** (we want the full subtree).
5. **Commit**.

The task is queued — it will run the next time the device informs. Either wait for the periodic inform (default 60s if you set `periodic-inform-interval=60`, otherwise much longer) or force one from the router:

```
/tr069-client inform
```

Refresh the device page in GenieACS. The parameter tree on the right side should populate.

**Look for:**
- `Device.DeviceInfo.SerialNumber`
- `Device.DeviceInfo.ModelName`
- `Device.DeviceInfo.SoftwareVersion`
- `Device.DeviceInfo.HardwareVersion`
- `Device.DeviceInfo.UpTime`
- `Device.DeviceInfo.X_MIKROTIK_SystemIdentity` ← the key one
- `Device.IP.Interface.*.IPv4Address.*.IPAddress`
- `Device.WiFi.SSID.*.SSID`
- `Device.WiFi.AccessPoint.*.Security.KeyPassphrase`
- `Device.Ethernet.Interface.*.Status`

---

## Step 2 — Fall back to `InternetGatewayDevice.` if the `Device.` tree is sparse

If `Device.` is empty or missing the parameters above, repeat Step 1 with parameter path:

```
InternetGatewayDevice.
```

Look for the same names but under that root, e.g.:

- `InternetGatewayDevice.DeviceInfo.X_MIKROTIK_SystemIdentity`

Older RouterOS versions are more likely to use the `InternetGatewayDevice.` (TR-098) tree; newer versions tend toward `Device.` (TR-181).

---

## Step 3 — Record what you find

For each test router, capture in a quick note (paste into `docs/parameter-discovery-results.md` when you run this):

| RouterOS | Identity path | SerialNumber path | WiFi SSID path | KeyPassphrase exposed? |
|---|---|---|---|---|
| 7.20.4 | ? | ? | ? | yes/no |
| 7.20.6 | ? | ? | ? | yes/no |
| 7.22.2 | ? | ? | ? | yes/no |

If the Identity path differs across versions, the bootstrap provision will need both branches with a fallback (try `Device.` first; if the value is null, try `InternetGatewayDevice.`).

---

## Step 4 — Sanity-check via the NBI API

Once parameters are discovered, you can verify they're stored in MongoDB by querying the NBI:

```
docker exec -it genieacs sh -c \
  'curl -s "http://127.0.0.1:7557/devices/?query={\"_id\":\"DEVICE_ID_HERE\"}" | head -c 4000'
```

(Replace `DEVICE_ID_HERE` with the actual GenieACS DeviceID. Note: it's URL-encoded in the UI but should be passed raw to curl. Quoting can be tricky — use single quotes around the outer shell command and escape inner quotes as shown.)

---

## Common gotchas

- **Empty result on first inform.** `getParameterNames` only runs when the device informs. Force with `/tr069-client inform` on the MikroTik or wait for the periodic interval.
- **Tree under-populated.** MikroTik's TR-069 implementation has been reported to expose only what's been recently used — sometimes you need to enable a feature on the router for its parameters to appear.
- **WiFi parameters missing on routers used purely as wired devices.** Models without an active WiFi interface won't expose `Device.WiFi.*`.
- **`KeyPassphrase` returns empty string instead of the actual passphrase on some RouterOS versions.** Some versions intentionally hide it from `GetParameterValues` even when the path exists.

---

## Output

Save your findings to `docs/parameter-discovery-results.md` so the bootstrap provision can be tightened to actual paths. The current `provisions/bootstrap.js` and `provisions/bootstrap-conservative.js` use the most likely (`Device.*`) paths and should work on RouterOS 7.x; adjust if discovery shows otherwise.
