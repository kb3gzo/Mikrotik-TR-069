// GenieACS provision: reboot-device
//
// Reboots a MikroTik via TR-069. Called from the API wrapper when the
// bb-mikrotik UISP plugin issues POST /v1/devices/{serial}/reboot
// (which the plugin gates behind a confirm modal).
//
// Paste the body into:
//   GenieACS Admin UI -> Provisions -> Add new -> Name: "reboot-device"
//
// No arguments.
//
// PATH NOTE: TR-181 defines a writable `Device.Reboot` parameter that,
// when set to true, triggers a device reboot. MikroTik may expose this
// directly OR may require an X_MIKROTIK_Reboot extension method. Verify
// during parameter discovery; if Device.Reboot doesn't exist on our
// fleet's RouterOS version, swap to declare() against the X_MIKROTIK_*
// path or use the GenieACS built-in `reboot` task instead of a provision.

log("reboot-device: requesting reboot");

declare(
    "Device.Reboot",
    {value: now},
    {value: true}
);

log("reboot-device: queued");
