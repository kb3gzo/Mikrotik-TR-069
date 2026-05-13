<?php

declare(strict_types=1);

namespace BB\Mikrotik\Controllers;

use BB\Mikrotik\Audit\AuditLogger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /v1/audit — read recent audit rows.
 *
 * Filters supported via query string:
 *   ?serial=XYZ123     — only rows for that serial
 *   ?action=set_wifi   — only that action
 *   ?limit=N           — cap result count (default 100, max 1000)
 */
final class AuditController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $q = $req->getQueryParams();
        $rows = $this->audit->recent(
            filter: [
                'serial_number' => $q['serial'] ?? null,
                'action'        => $q['action'] ?? null,
            ],
            limit: isset($q['limit']) ? (int) $q['limit'] : 100,
        );

        $res->getBody()->write(json_encode([
            'count' => count($rows),
            'rows'  => $rows,
        ]));
        return $res->withHeader('Content-Type', 'application/json');
    }
}
