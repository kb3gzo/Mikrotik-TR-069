// GenieACS provision: bootstrap-conservative
//
// Same as bootstrap.js BUT does NOT pull customer WiFi passphrases.
// Use this if the policy decision is "don't inventory passphrases in
// MongoDB" — we can still PUSH passphrases to routers via separate
// provisions without ever reading them back.
//
// Paste the body into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "bootstrap"
// (i.e. give it the same provision name as bootstrap.js — pick one).

log("bootstrap-conservative: requesting inventory (no WiFi passphrases)");

// Identity / inventory
declare("Device.DeviceInfo.SerialNumber", {value: 1});
declare("Device.DeviceInfo.ModelName", {value: 1});
declare("Device.DeviceInfo.SoftwareVersion", {value: 1});
declare("Device.DeviceInfo.HardwareVersion", {value: 1});
declare("Device.DeviceInfo.UpTime", {value: 1});
declare("Device.DeviceInfo.X_MIKROTIK_SystemIdentity", {value: 1});

// IP addressing
declare("Device.IP.Interface.*.IPv4Address.*.IPAddress", {value: 1});

// Ethernet status
declare("Device.Ethernet.Interface.*.Status", {value: 1});

// WiFi (SSID + security mode only — NO KeyPassphrase)
declare("Device.WiFi.SSID.*.SSID", {value: 1});
declare("Device.WiFi.SSID.*.Enable", {value: 1});
declare("Device.WiFi.AccessPoint.*.SSIDReference", {value: 1});
declare("Device.WiFi.AccessPoint.*.Security.ModeEnabled", {value: 1});

log("bootstrap-conservative: done");
