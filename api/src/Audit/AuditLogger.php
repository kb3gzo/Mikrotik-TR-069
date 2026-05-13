<?php

declare(strict_types=1);

namespace BB\Mikrotik\Audit;

use PDO;

/**
 * Append-only audit log.
 *
 * Every mutating endpoint writes one row before responding. The schema
 * lives in api/db/migrations/001_create_audit.sql.
 *
 * Passphrases are NEVER stored in plaintext in the request_json field.
 * The DeviceController redacts them and stores a SHA-256 fingerprint
 * in the passphrase_fingerprint column instead.
 */
final class AuditLogger
{
    public function __construct(private readonly PDO $pdo) {}

    public function log(array $row): int
    {
        $sql = <<<SQL
            INSERT INTO api_audit
                (caller_ip, http_method, path, serial_number,
                 action, request_json, response_status, response_summary,
                 genieacs_task_id, passphrase_fingerprint)
            VALUES
                (:caller_ip, :http_method, :path, :serial_number,
                 :action, :request_json, :response_status, :response_summary,
                 :genieacs_task_id, :passphrase_fingerprint)
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':caller_ip'              => $row['caller_ip']              ?? null,
            ':http_method'            => $row['http_method']            ?? null,
            ':path'                   => $row['path']                   ?? null,
            ':serial_number'          => $row['serial_number']          ?? null,
            ':action'                 => $row['action']                 ?? null,
            ':request_json'           => isset($row['request_json'])
                ? (is_string($row['request_json']) ? $row['request_json'] : json_encode($row['request_json']))
                : null,
            ':response_status'        => $row['response_status']        ?? null,
            ':response_summary'       => $row['response_summary']       ?? null,
            ':genieacs_task_id'       => $row['genieacs_task_id']       ?? null,
            ':passphrase_fingerprint' => $row['passphrase_fingerprint'] ?? null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function recent(array $filter = [], int $limit = 100): array
    {
        $where = [];
        $params = [];
        if (!empty($filter['serial_number'])) {
            $where[] = 'serial_number = :serial';
            $params[':serial'] = $filter['serial_number'];
        }
        if (!empty($filter['action'])) {
            $where[] = 'action = :action';
            $params[':action'] = $filter['action'];
        }

        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $limit = max(1, min(1000, $limit));

        $sql = "SELECT * FROM api_audit {$sqlWhere} ORDER BY id DESC LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
