<?php

declare(strict_types=1);

namespace BB\Mikrotik;

use RuntimeException;

/**
 * Strongly-typed config loaded from the environment.
 *
 * All required env vars are listed in api/.env.example.
 */
final class Config
{
    public function __construct(
        public readonly string $nbiBaseUrl,        // e.g. http://127.0.0.1:7557
        public readonly string $sharedSecret,      // HMAC secret shared with the UISP plugin
        public readonly int    $hmacMaxSkew,       // seconds; 300 by default
        public readonly string $dbDsn,             // mysql:host=127.0.0.1;dbname=bb_mikrotik;charset=utf8mb4
        public readonly string $dbUser,
        public readonly string $dbPassword,
        public readonly string $logPath,           // e.g. /var/log/bb-mikrotik/wrapper.log
        public readonly int    $offlineThresholdSec, // device considered offline if last_inform older than this
        public readonly bool   $debug,
    ) {}

    public static function fromEnv(): self
    {
        return new self(
            nbiBaseUrl:          self::req('NBI_BASE_URL'),
            sharedSecret:        self::req('SHARED_SECRET'),
            hmacMaxSkew:         (int) self::opt('HMAC_MAX_SKEW_SECONDS', '300'),
            dbDsn:               self::req('DB_DSN'),
            dbUser:              self::req('DB_USER'),
            dbPassword:          self::req('DB_PASSWORD'),
            logPath:             self::opt('LOG_PATH', __DIR__ . '/../var/wrapper.log'),
            offlineThresholdSec: (int) self::opt('OFFLINE_THRESHOLD_SECONDS', '900'),
            debug:               self::opt('APP_DEBUG', '0') === '1',
        );
    }

    private static function req(string $key): string
    {
        $v = $_ENV[$key] ?? getenv($key) ?: '';
        if ($v === '') {
            throw new RuntimeException("Required env var $key is not set");
        }
        return $v;
    }

    private static function opt(string $key, string $default): string
    {
        $v = $_ENV[$key] ?? getenv($key);
        return ($v === false || $v === null || $v === '') ? $default : (string) $v;
    }
}
