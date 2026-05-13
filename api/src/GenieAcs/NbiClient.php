<?php

declare(strict_types=1);

namespace BB\Mikrotik\GenieAcs;

use BB\Mikrotik\Config;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

/**
 * Thin client around the GenieACS NBI (Northbound Interface).
 *
 * NBI is HTTP+JSON on port 7557 by default; we hit it through Guzzle
 * with the base URI set in Config. NBI itself has no auth — that's why
 * the wrapper only ever talks to it on 127.0.0.1.
 *
 * NBI query language is a JSON object passed as the `query` query
 * parameter. We use it to filter by the `_deviceId._SerialNumber`
 * field that GenieACS extracts from inform DeviceIdStruct, which is
 * the most stable join key for our purposes.
 */
final class NbiClient
{
    public function __construct(
        private readonly GuzzleClient $http,
        private readonly Config $config,
    ) {}

    /**
     * Find a device by its MikroTik serial number.
     *
     * Returns the raw NBI device document (a deeply nested associative
     * array of the parameter tree GenieACS has stored), or null if no
     * device matches.
     */
    public function findBySerial(string $serial): ?array
    {
        $query = ['_deviceId._SerialNumber' => $serial];

        $resp = $this->http->request('GET', '/devices/', [
            'query' => [
                'query' => json_encode($query),
            ],
        ]);

        $code = $resp->getStatusCode();
        if ($code !== 200) {
            throw new RuntimeException("NBI returned HTTP {$code} on findBySerial");
        }

        $rows = json_decode((string) $resp->getBody(), true);
        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }

        // If the same serial somehow shows up twice (shouldn't) take the
        // most recently informed one.
        usort($rows, function ($a, $b) {
            $ai = (string) ($a['_lastInform'] ?? '');
            $bi = (string) ($b['_lastInform'] ?? '');
            return strcmp($bi, $ai);
        });

        return $rows[0];
    }

    /**
     * Queue a task on a device. Returns the task ID assigned by NBI.
     *
     * `connection_request=1` tells NBI to immediately send a connection
     * request to the device so the task runs now (not at the next
     * scheduled inform).
     */
    public function queueTask(string $genieAcsId, array $task, bool $connectionRequest = true): array
    {
        $resp = $this->http->request(
            'POST',
            '/devices/' . rawurlencode($genieAcsId) . '/tasks'
                . ($connectionRequest ? '?connection_request' : ''),
            [
                'json' => $task,
            ]
        );

        $code = $resp->getStatusCode();
        $body = json_decode((string) $resp->getBody(), true);

        if ($code >= 400) {
            throw new RuntimeException(
                "NBI returned HTTP {$code} on queueTask: " . json_encode($body)
            );
        }

        return is_array($body) ? $body : ['_id' => null, 'raw' => $body];
    }
}
