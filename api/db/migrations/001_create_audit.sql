-- bb-mikrotik wrapper — audit log table.
--
-- Apply once on a fresh database:
--
--   CREATE DATABASE bb_mikrotik
--     CHARACTER SET utf8mb4
--     COLLATE utf8mb4_unicode_ci;
--   CREATE USER 'bb_mikrotik'@'localhost' IDENTIFIED BY '...';
--   GRANT ALL ON bb_mikrotik.* TO 'bb_mikrotik'@'localhost';
--   FLUSH PRIVILEGES;
--   USE bb_mikrotik;
--   SOURCE 001_create_audit.sql;
--
-- Tested target: MariaDB 10.5+. Should also work on MySQL 8 with
-- minor warnings on the JSON column.

CREATE TABLE IF NOT EXISTS api_audit (
    id                     BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ts                     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    caller_ip              VARCHAR(64)  NULL,
    http_method            VARCHAR(8)   NULL,
    path                   VARCHAR(255) NULL,

    serial_number          VARCHAR(64)  NULL,
    action                 VARCHAR(64)  NULL,
    request_json           JSON         NULL,
    response_status        SMALLINT     NULL,
    response_summary       VARCHAR(255) NULL,
    genieacs_task_id       VARCHAR(64)  NULL,

    -- SHA-256 hex of any passphrase pushed in this request, so we can
    -- prove same-passphrase events without storing the value.
    passphrase_fingerprint CHAR(64)     NULL,

    INDEX idx_ts        (ts),
    INDEX idx_serial    (serial_number),
    INDEX idx_action    (action),
    INDEX idx_status    (response_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
