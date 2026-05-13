<?php

declare(strict_types=1);

namespace BB\Mikrotik\GenieAcs;

use BB\Mikrotik\Config;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Flattens GenieACS's nested NBI device document into the flat shape
 * the UISP plugin expects.
 *
 * GenieACS stores each parameter as `{_value: ..., _timestamp: ...,
 * _writable: ...}` nested under the parameter path. This class hides
 * that and gives us a clean response.
 *
 * Parameter paths assumed (TR-181 Device.* tree). If parameter
 * discovery on the actual fleet shows InternetGatewayDevice.* paths,
 * extend `getValue` with a fallback list per field.
 */
final class DeviceMapper
{
    public function __construct(private readonly Config $config) {}

    public function toApi(array $doc): array
    {
        $lastInformIso = (string) ($doc['_lastInform'] ?? '');
        $lastInformTs  = $this->isoToTs($lastInformIso);

        $online = $lastInformTs !== null
            && (time() - $lastInformTs) < $this->config->offlineThresholdSec;

        $uptimeSec = (int) $this->getValue($doc, 'Device.DeviceInfo.UpTime');
        $uptimeHuman = $uptimeSec > 0 ? $this->humanizeUptime($uptimeSec) : '';

        return [
            'genieacs_id'       => (string) ($doc['_id'] ?? ''),
            'serial'            => (string) $this->getValue($doc, 'Device.DeviceInfo.SerialNumber'),
            'identity'          => (string) $this->getValue($doc, 'Device.DeviceInfo.X_MIKROTIK_SystemIdentity'),
            'model'             => (string) $this->getValue($doc, 'Device.DeviceInfo.ModelName'),
            'software'          => (string) $this->getValue($doc, 'Device.DeviceInfo.SoftwareVersion'),
            'hardware'          => (string) $this->getValue($doc, 'Device.DeviceInfo.HardwareVersion'),
            'primary_ip'        => $this->firstIp($doc),
            'uptime_seconds'    => $uptimeSec,
            'uptime_human'      => $uptimeHuman,
            'ssids'             => $this->ssids($doc),
            'last_inform_iso'   => $lastInformIso,
            'last_inform_age_s' => $lastInformTs !== null ? max(0, time() - $lastInformTs) : null,
            'online'            => $online,
        ];
    }

    /**
     * Resolve a dot-notated parameter path inside the NBI document and
     * return its `_value`. Returns null if absent.
     */
    private function getValue(array $doc, string $path): mixed
    {
        $parts = explode('.', $path);
        $cur = $doc;
        foreach ($parts as $p) {
            if (!is_array($cur) || !array_key_exists($p, $cur)) {
                return null;
            }
            $cur = $cur[$p];
        }
        // Leaf node: GenieACS stores `_value`.
        return is_array($cur) ? ($cur['_value'] ?? null) : $cur;
    }

    /**
     * Pull the first non-loopback IPv4 address from
     * Device.IP.Interface.*.IPv4Address.*.IPAddress.
     */
    private function firstIp(array $doc): string
    {
        $ifaces = $doc['Device']['IP']['Interface'] ?? [];
        if (!is_array($ifaces)) {
            return '';
        }
        foreach ($ifaces as $key => $iface) {
            if (!is_numeric($key) || !is_array($iface)) {
                continue;
            }
            $addrs = $iface['IPv4Address'] ?? [];
            if (!is_array($addrs)) {
                continue;
            }
            foreach ($addrs as $akey => $addr) {
                if (!is_numeric($akey) || !is_array($addr)) {
                    continue;
                }
                $ip = (string) ($addr['IPAddress']['_value'] ?? '');
                if ($ip === '' || str_starts_with($ip, '127.')) {
                    continue;
                }
                return $ip;
            }
        }
        return '';
    }

    /**
     * List of currently-configured SSIDs (string[]).
     */
    private function ssids(array $doc): array
    {
        $out = [];
        $ssidNodes = $doc['Device']['WiFi']['SSID'] ?? [];
        if (!is_array($ssidNodes)) {
            return [];
        }
        foreach ($ssidNodes as $key => $node) {
            if (!is_numeric($key) || !is_array($node)) {
                continue;
            }
            $ssid = (string) ($node['SSID']['_value'] ?? '');
            if ($ssid !== '') {
                $out[] = $ssid;
            }
        }
        return $out;
    }

    private function isoToTs(string $iso): ?int
    {
        if ($iso === '') return null;
        try {
            $dt = new DateTimeImmutable($iso, new DateTimeZone('UTC'));
            return $dt->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    private function humanizeUptime(int $sec): string
    {
        $days  = intdiv($sec, 86400);
        $hours = intdiv($sec % 86400, 3600);
        $mins  = intdiv($sec % 3600, 60);
        if ($days > 0) {
            return sprintf('%dd %dh', $days, $hours);
        }
        if ($hours > 0) {
            return sprintf('%dh %dm', $hours, $mins);
        }
        return sprintf('%dm', $mins);
    }
}
