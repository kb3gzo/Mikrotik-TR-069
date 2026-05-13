<?php

declare(strict_types=1);

namespace BB\Mikrotik;

use BB\Mikrotik\Auth\HmacAuth;
use BB\Mikrotik\Controllers\AuditController;
use BB\Mikrotik\Controllers\DeviceController;
use DI\Container;
use Dotenv\Dotenv;
use GuzzleHttp\Client as GuzzleClient;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PDO;
use Slim\App as SlimApp;
use Slim\Factory\AppFactory;

/**
 * Application factory: wires up DI, loads config, registers routes.
 *
 * Kept separate from the entrypoint so future test code can build the
 * app without HTTP serving.
 */
final class App
{
    public static function create(): SlimApp
    {
        // 1. Load .env
        $dotenv = Dotenv::createImmutable(dirname(__DIR__));
        $dotenv->safeLoad();
        $config = Config::fromEnv();

        // 2. DI container
        $container = new Container();

        $container->set(Config::class, $config);

        $container->set(Logger::class, function () use ($config) {
            $log = new Logger('bb-mikrotik');
            $log->pushHandler(new StreamHandler($config->logPath, Logger::INFO));
            return $log;
        });

        $container->set(PDO::class, function () use ($config) {
            $pdo = new PDO(
                $config->dbDsn,
                $config->dbUser,
                $config->dbPassword,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            return $pdo;
        });

        $container->set(GuzzleClient::class, function () use ($config) {
            return new GuzzleClient([
                'base_uri' => $config->nbiBaseUrl,
                'timeout'  => 10,
                'http_errors' => false,
            ]);
        });

        AppFactory::setContainer($container);
        $app = AppFactory::create();

        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware($config->debug, true, true);

        // 3. Routes — all under /v1, all behind HMAC auth
        $app->group('/v1', function ($g) {
            $g->get('/devices/{serial}', [DeviceController::class, 'show']);

            // Phase 2 — mutating endpoints. Stubs return 501 for now.
            $g->post('/devices/{serial}/inform', [DeviceController::class, 'forceInform']);
            $g->post('/devices/{serial}/wifi',   [DeviceController::class, 'setWifi']);
            $g->post('/devices/{serial}/reboot', [DeviceController::class, 'reboot']);

            $g->get('/audit', [AuditController::class, 'index']);
        })->add(HmacAuth::class);

        // Health check (no auth) — for the wrapper's nginx upstream check.
        $app->get('/healthz', function ($req, $res) {
            $res->getBody()->write(json_encode(['ok' => true]));
            return $res->withHeader('Content-Type', 'application/json');
        });

        return $app;
    }
}
