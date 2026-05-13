<?php
/**
 * bb-mikrotik plugin — Service-page iframe content.
 *
 * SCAFFOLD: This file shows the intended flow. Before it can ship, two
 * things must be confirmed against the target UISP versions (V1.75 and
 * V2.4.155):
 *
 *   1. How UISP passes signed plugin params on each version
 *      (signature header name, param shape, HMAC algorithm).
 *      See: Ubiquiti-App/UCRM-plugins reference plugin.
 *
 *   2. The exact UCRM/UISP plugin config-reading API in PHP.
 *      Examples in Ubiquiti-App/UCRM-plugins use a helper that reads
 *      from data/config.json after install — verify the same works
 *      on V1.75.
 *
 * Once those are confirmed, the TODO blocks below get fleshed out.
 *
 * The HTML output is plain (no framework) so it works inside the
 * iframe regardless of UISP version's CSS. CSS can be inlined later
 * for polish.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// 1. Load plugin config saved during install/configure.
// ---------------------------------------------------------------------------

// TODO: replace with the UCRM/UISP plugin SDK call. Pattern from
// Ubiquiti-App/UCRM-plugins example plugins:
//
//   require __DIR__ . '/vendor/autoload.php';
//   $config = (new UCRMPluginSDK())->getConfiguration();
//
// For the scaffold we just read data/config.json directly.
$configPath = __DIR__ . '/data/config.json';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Plugin not yet configured. Configure it in UISP Plugins → bb-mikrotik → Settings.');
}
$config = json_decode(file_get_contents($configPath), true) ?: [];

$wrapperBase  = rtrim($config['wrapper_base_url'] ?? '', '/');
$wrapperKey   = $config['wrapper_shared_secret'] ?? '';
$genieAcsBase = rtrim($config['genieacs_ui_base_url'] ?? '', '/');
$attrKey      = $config['custom_attribute_key'] ?? 'mikrotik_serial';

if (!$wrapperBase || !$wrapperKey) {
    http_response_code(500);
    exit('Plugin config is missing wrapper_base_url or wrapper_shared_secret.');
}

// ---------------------------------------------------------------------------
// 2. Read and validate the signed plugin params.
// ---------------------------------------------------------------------------

// TODO: replace with the UCRM/UISP-provided helper. The pattern is roughly:
//
//   $params = (new UCRMPluginSDK())->getServicePageContext();
//   $serviceId = (int) $params['serviceId'];
//
// For now we read $_GET['serviceId'] and trust it — DO NOT ship like this.
$serviceId = isset($_GET['serviceId']) ? (int) $_GET['serviceId'] : 0;
if ($serviceId <= 0) {
    http_response_code(400);
    exit('Missing serviceId.');
}

// ---------------------------------------------------------------------------
// 3. Read the MikroTik serial from UISP CRM.
// ---------------------------------------------------------------------------

/**
 * TODO: replace with UCRM plugin SDK call that already has the App Key.
 * Example pattern (verify exact class names):
 *
 *   $service = (new UCRMPluginSDK())->getApiCRM()->get("services/{$serviceId}");
 *
 * For now we just sketch the HTTP call.
 */
function uispCrmGetService(int $serviceId): ?array
{
    // SDK handles base URL + auth. Sketch only:
    // $crm = (new UCRMPluginSDK())->getApiCRM();
    // return $crm->get("services/{$serviceId}");
    return null; // placeholder
}

$service = uispCrmGetService($serviceId);

if (!$service) {
    render_panel([
        'title'   => 'MikroTik',
        'state'   => 'error',
        'message' => 'Could not read Service from UISP CRM. Check the plugin App Key permissions.',
    ]);
    exit;
}

$serial = null;
foreach (($service['attributes'] ?? []) as $a) {
    if (($a['key'] ?? '') === $attrKey) {
        $serial = trim((string) ($a['value'] ?? ''));
        break;
    }
}

if (!$serial) {
    render_panel([
        'title'   => 'MikroTik',
        'state'   => 'unset',
        'message' => sprintf(
            'No MikroTik serial set on this Service (custom attribute "%s"). Set one to enable the panel.',
            htmlspecialchars($attrKey)
        ),
    ]);
    exit;
}

// ---------------------------------------------------------------------------
// 4. Call the API wrapper for live state.
// ---------------------------------------------------------------------------

/**
 * HMAC-signed call to the wrapper.
 *
 * Signature scheme MUST match api/src/Auth/HmacAuth.php:
 *
 *   payload = "<ts>\n<METHOD>\n<path>\n<sha256(body)>"
 *   sig     = hex hmac_sha256(SHARED_SECRET, payload)
 *
 * Body is "" for GET. The path passed in MUST start with "/" and
 * include the full URI path the wrapper sees (i.e. the part after
 * the host:port).
 */
function wrapperCall(
    string $base,
    string $secret,
    string $method,
    string $path,
    string $body = ''
): array {
    $ts       = (string) time();
    $bodyHash = hash('sha256', $body);
    $payload  = $ts . "\n" . strtoupper($method) . "\n" . $path . "\n" . $bodyHash;
    $sig      = hash_hmac('sha256', $payload, $secret);

    $headers = [
        'X-BB-Timestamp: ' . $ts,
        'X-BB-Signature: ' . $sig,
        'Accept: application/json',
    ];
    if ($body !== '') {
        $headers[] = 'Content-Type: application/json';
    }

    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $body !== '' ? $body : null,
    ]);
    $respBody = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($respBody === false) {
        return ['ok' => false, 'status' => 0, 'error' => $err ?: 'curl failure'];
    }
    $decoded = json_decode($respBody, true);
    return [
        'ok'     => $code >= 200 && $code < 300,
        'status' => $code,
        'data'   => $decoded,
        'raw'    => $respBody,
    ];
}

// The wrapper mounts v1 routes at /v1/*. Sign the FULL path the
// wrapper will see (i.e. starts with /v1) so the HMAC matches what
// HmacAuth computes on the server side.
$resp = wrapperCall(
    $wrapperBase,
    $wrapperKey,
    'GET',
    '/v1/devices/' . rawurlencode($serial),
    ''
);

if (!$resp['ok']) {
    render_panel([
        'title'   => 'MikroTik (' . htmlspecialchars($serial) . ')',
        'state'   => 'error',
        'message' => sprintf(
            'Could not reach API wrapper (HTTP %s). %s',
            $resp['status'],
            isset($resp['error']) ? htmlspecialchars((string) $resp['error']) : ''
        ),
    ]);
    exit;
}

$device = $resp['data'] ?? [];

render_panel([
    'title'        => 'MikroTik ' . htmlspecialchars($device['identity'] ?? $serial),
    'state'        => ($device['online'] ?? false) ? 'online' : 'offline',
    'serial'       => $serial,
    'identity'     => $device['identity']        ?? '',
    'model'        => $device['model']           ?? '',
    'software'     => $device['software']        ?? '',
    'ip'           => $device['primary_ip']      ?? '',
    'uptime'       => $device['uptime_human']    ?? '',
    'ssids'        => $device['ssids']           ?? [],
    'last_inform'  => $device['last_inform_iso'] ?? '',
    'genieacs_url' => $genieAcsBase
        ? ($genieAcsBase . '/#!/devices/' . rawurlencode($device['genieacs_id'] ?? ''))
        : '',
]);

// ---------------------------------------------------------------------------
// Rendering
// ---------------------------------------------------------------------------

function render_panel(array $ctx): void
{
    header('Content-Type: text/html; charset=utf-8');
    $title = $ctx['title'] ?? 'MikroTik';
    $state = $ctx['state'] ?? 'unknown';

    echo '<!doctype html><html><head><meta charset="utf-8"><style>
        body { font: 14px/1.4 -apple-system, "Segoe UI", sans-serif; margin: 8px; color: #222; }
        h1 { font-size: 16px; margin: 0 0 6px; }
        .state { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; font-weight: 600; }
        .state.online  { background: #d4edda; color: #155724; }
        .state.offline { background: #f8d7da; color: #721c24; }
        .state.unset, .state.error, .state.unknown { background: #fff3cd; color: #856404; }
        dl { display: grid; grid-template-columns: max-content auto; column-gap: 10px; row-gap: 2px; margin: 8px 0; }
        dt { color: #666; }
        dd { margin: 0; }
        ul { margin: 4px 0 0; padding-left: 18px; }
        a { color: #0366d6; }
    </style></head><body>';

    echo '<h1>' . $title . ' <span class="state ' . htmlspecialchars($state) . '">'
        . htmlspecialchars(strtoupper($state)) . '</span></h1>';

    if (in_array($state, ['unset', 'error', 'unknown'], true)) {
        echo '<p>' . htmlspecialchars($ctx['message'] ?? '') . '</p>';
        echo '</body></html>';
        return;
    }

    echo '<dl>';
    foreach ([
        'Serial'      => $ctx['serial'] ?? '',
        'Identity'    => $ctx['identity'] ?? '',
        'Model'       => $ctx['model'] ?? '',
        'RouterOS'    => $ctx['software'] ?? '',
        'Primary IP'  => $ctx['ip'] ?? '',
        'Uptime'      => $ctx['uptime'] ?? '',
        'Last inform' => $ctx['last_inform'] ?? '',
    ] as $label => $v) {
        if ($v === '' || $v === null) continue;
        echo '<dt>' . htmlspecialchars($label) . '</dt><dd>' . htmlspecialchars((string) $v) . '</dd>';
    }
    echo '</dl>';

    $ssids = $ctx['ssids'] ?? [];
    if ($ssids) {
        echo '<div><strong>WiFi SSIDs</strong><ul>';
        foreach ($ssids as $s) {
            echo '<li>' . htmlspecialchars((string) $s) . '</li>';
        }
        echo '</ul></div>';
    }

    if (!empty($ctx['genieacs_url'])) {
        echo '<p><a href="' . htmlspecialchars($ctx['genieacs_url']) . '" target="_blank" rel="noopener">Open in GenieACS</a></p>';
    }

    echo '</body></html>';
}
