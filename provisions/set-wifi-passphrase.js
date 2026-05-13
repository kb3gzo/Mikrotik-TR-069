// GenieACS provision: set-wifi-passphrase
//
// Pushes a new WiFi passphrase to a single MikroTik. Called from the
// API wrapper when the bb-mikrotik UISP plugin issues
// POST /v1/devices/{serial}/wifi with a `passphrase` field.
//
// Paste the body into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "set-wifi-passphrase"
//
// Argument convention:
//   args[0] = new passphrase string (8+ chars, WPA2 minimum)
//
// The wrapper queues this task with:
//   { name: "provision", provision: "set-wifi-passphrase", provisionArgs: ["NewPass"] }
//
// SECURITY NOTE: arg comes through GenieACS task storage in MongoDB,
// then through the device. If audit retention matters, prefer issuing
// this provision and immediately following with a task to confirm
// success rather than logging the value anywhere upstream.

log("set-wifi-passphrase: pushing passphrase");

var newPass = args[0];

if (!newPass || typeof newPass !== "string" || newPass.length < 8) {
    log("set-wifi-passphrase: ERROR: passphrase missing or shorter than 8 chars");
    return;
}

declare(
    "Device.WiFi.AccessPoint.1.Security.KeyPassphrase",
    {value: now},
    {value: newPass}
);

log("set-wifi-passphrase: queued");
