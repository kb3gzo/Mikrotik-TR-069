// GenieACS provision: bootstrap
// Runs on first contact (BOOTSTRAP event) and any time the
// initial-bootstrap preset re-fires. Requests the inventory parameters
// we want stored for every MikroTik in the fleet.
//
// Paste the body of this file (without these comments, optional) into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "bootstrap"
//
// Bind it to the BOOTSTRAP event via the initial-bootstrap preset
// (see presets/initial-bootstrap.md).
//
// Includes WiFi KeyPassphrase. If you don't want to inventory customer
// WiFi passphrases in MongoDB, use bootstrap-conservative.js instead.
//
// Paths assume the TR-181 (Device.*) data model that current RouterOS 7.x
// MikroTik firmware exposes. Run docs/parameter-discovery-runbook.md
// against representative devices before trusting these paths in
// production. If a device only exposes the TR-098 (InternetGatewayDevice.*)
// tree, we'll need a second provision branch.

log("bootstrap: requesting inventory parameters");

// Identity / inventory
declare("Device.DeviceInfo.SerialNumber", {value: 1});
declare("Device.DeviceInfo.ModelName", {value: 1});
declare("Device.DeviceInfo.SoftwareVersion", {value: 1});
declare("Device.DeviceInfo.HardwareVersion", {value: 1});
declare("Device.DeviceInfo.UpTime", {value: 1});
declare("Device.DeviceInfo.X_MIKROTIK_SystemIdentity", {value: 1});

// IP addressing — wildcards expand to every interface/address instance
declare("Device.IP.Interface.*.IPv4Address.*.IPAddress", {value: 1});

// Ethernet status
declare("Device.Ethernet.Interface.*.Status", {value: 1});

// WiFi
declare("Device.WiFi.SSID.*.SSID", {value: 1});
declare("Device.WiFi.SSID.*.Enable", {value: 1});
declare("Device.WiFi.AccessPoint.*.SSIDReference", {value: 1});
declare("Device.WiFi.AccessPoint.*.Security.ModeEnabled", {value: 1});
declare("Device.WiFi.AccessPoint.*.Security.KeyPassphrase", {value: 1});

log("bootstrap: done");
