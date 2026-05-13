// GenieACS provision: set-wifi
//
// Combined SSID + passphrase push in a single provision call. Used by
// the wrapper when the bb-mikrotik UISP plugin sends BOTH fields in
// one POST /v1/devices/{serial}/wifi request.
//
// Either arg can be empty/null to skip that field — letting the
// wrapper push just one of the two without juggling two provisions.
//
// Paste the body into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "set-wifi"
//
// Argument convention:
//   args[0] = new SSID (string, or "" to skip)
//   args[1] = new passphrase (string of length >=8, or "" to skip)

log("set-wifi: combined push");

var newSsid = args[0];
var newPass = args[1];

if (newSsid && typeof newSsid === "string" && newSsid.length > 0) {
    declare(
        "Device.WiFi.SSID.1.SSID",
        {value: now},
        {value: newSsid}
    );
    log("set-wifi: SSID queued");
}

if (newPass && typeof newPass === "string" && newPass.length >= 8) {
    declare(
        "Device.WiFi.AccessPoint.1.Security.KeyPassphrase",
        {value: now},
        {value: newPass}
    );
    log("set-wifi: passphrase queued");
}

log("set-wifi: done");
