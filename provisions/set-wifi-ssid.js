// GenieACS provision: set-wifi-ssid
//
// Pushes a new SSID to a single MikroTik. Called from the API wrapper
// when the bb-mikrotik UISP plugin issues POST /v1/devices/{serial}/wifi
// with an `ssid` field.
//
// Paste the body into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "set-wifi-ssid"
//
// Argument convention (from GenieACS docs):
//   args[0] = new SSID string
//
// The wrapper queues this task with:
//   { name: "provision", provision: "set-wifi-ssid", provisionArgs: ["NewSSID"] }
//
// Path: assumes a single primary SSID at index 1. If discovery shows
// MikroTiks expose multiple SSID entries (2.4GHz / 5GHz separately),
// extend to write all relevant indices.

log("set-wifi-ssid: pushing SSID");

var newSsid = args[0];

if (!newSsid || typeof newSsid !== "string") {
    log("set-wifi-ssid: ERROR: missing or invalid args[0]");
    return;
}

declare(
    "Device.WiFi.SSID.1.SSID",
    {value: now},
    {value: newSsid}
);

log("set-wifi-ssid: queued");
