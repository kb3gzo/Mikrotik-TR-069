<?php
/**
 * bb-mikrotik plugin — install hook.
 *
 * Runs once when the plugin is installed in UISP CRM. Idempotent: safe
 * if it has already run (just exits early).
 *
 * What it does:
 *   - Checks whether a Service-level custom attribute with key
 *     `mikrotik_serial` already exists.
 *   - If not, creates it.
 *
 * SCAFFOLD: needs verification against the UCRM plugin SDK on both
 * UISP V1.75 and V2.4.155. The CRM custom-attributes API
 * (/custom-attributes) is documented and stable across versions, but
 * the SDK helper class name has changed at least once historically.
 *
 * Hook contract (from UCRM-plugins docs):
 *   - Receives no arguments.
 *   - Exits non-zero to signal install failure (UISP will roll back).
 *   - stdout/stderr land in the plugin install log.
 */

declare(strict_types=1);

// TODO: replace with the official plugin SDK once verified on both UISP versions.
// Pattern from Ubiquiti-App/UCRM-plugins examples:
//
//   require __DIR__ . '/../vendor/autoload.php';
//   $sdk = new Ubnt\UcrmPluginSdk\Service\UcrmApi(new UcrmOptionsManager(...));
//
// For the scaffold we sketch the raw HTTP call.

const ATTRIBUTE_KEY  = 'mikrotik_serial';
const ATTRIBUTE_NAME = 'MikroTik Serial';
const ATTRIBUTE_TYPE = 'string';
const ATTACHED_TO    = 'service';

/**
 * Call the local CRM API. The plugin SDK normally provides base URL +
 * App Key automatically; here we read them from the standard locations.
 *
 * @return array{ok: bool, status: int, data: mixed, error?: string}
 */
function crmApi(string $method, string $path, ?array $body = null): array
{
    // The plugin SDK gives this for free. Sketch only:
    $base = getenv('UCRM_API_URL') ?: '';      // injected by UCRM runtime
    $key  = getenv('UCRM_API_TOKEN') ?: '';    // injected by UCRM runtime

    if ($base === '' || $key === '') {
        return [
            'ok'     => false,
            'status' => 0,
            'data'   => null,
            'error'  => 'UCRM_API_URL / UCRM_API_TOKEN not set in plugin env',
        ];
    }

    $ch = curl_init(rtrim($base, '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'X-Auth-App-Key: ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => $body !== null ? json_encode($body) : null,
    ]);

    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => $code, 'data' => null, 'error' => $err];
    }

    return [
        'ok'     => $code >= 200 && $code < 300,
        'status' => $code,
        'data'   => json_decode((string) $raw, true),
    ];
}

fwrite(STDOUT, "bb-mikrotik install hook starting\n");

// Look up existing custom attributes. Filter to Service-scope.
$existing = crmApi('GET', '/custom-attributes');

if (!$existing['ok']) {
    fwrite(STDERR, sprintf(
        "Could not list custom attributes (HTTP %d): %s\n",
        $existing['status'],
        $existing['error'] ?? 'unknown'
    ));
    exit(1);
}

$alreadyHave = false;
foreach (($existing['data'] ?? []) as $a) {
    if (
        ($a['key'] ?? '') === ATTRIBUTE_KEY
        && ($a['attributeType'] ?? '') === ATTACHED_TO
    ) {
        $alreadyHave = true;
        break;
    }
}

if ($alreadyHave) {
    fwrite(STDOUT, "Custom attribute '" . ATTRIBUTE_KEY . "' already exists on Service — nothing to do.\n");
    exit(0);
}

fwrite(STDOUT, "Creating custom attribute '" . ATTRIBUTE_KEY . "' on Service...\n");

$create = crmApi('POST', '/custom-attributes', [
    'name'          => ATTRIBUTE_NAME,
    'key'           => ATTRIBUTE_KEY,
    // The exact field name varies in older UCRM/UISP versions:
    //   v2.x:  "attributeType" with value "service" | "client" | "invoice"
    //   v1.x:  same — but worth verifying on V1.75 before treating as stable
    'attributeType' => ATTACHED_TO,
    // Data type of the value. UCRM accepts "string", "number", "date".
    'type'          => ATTRIBUTE_TYPE,
]);

if (!$create['ok']) {
    fwrite(STDERR, sprintf(
        "Failed to create custom attribute (HTTP %d): %s\n",
        $create['status'],
        json_encode($create['data'])
    ));
    exit(1);
}

fwrite(STDOUT, "Custom attribute created.\n");
exit(0);
