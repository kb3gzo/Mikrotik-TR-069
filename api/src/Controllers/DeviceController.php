<?php

declare(strict_types=1);

namespace BB\Mikrotik\Controllers;

use BB\Mikrotik\Audit\AuditLogger;
use BB\Mikrotik\GenieAcs\DeviceMapper;
use BB\Mikrotik\GenieAcs\NbiClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /v1/devices/{serial} routes.
 *
 * Phase 1 (live): GET show.
 * Phase 2 (stubs): forceInform, setWifi, reboot — return 501 until the
 * matching GenieACS provisions are deployed and we've validated paths
 * via parameter discovery.
 */
final class DeviceController
{
    public function __construct(
        private readonly NbiClient $nbi,
        private readonly DeviceMapper $mapper,
        private readonly AuditLogger $audit,
    ) {}

    public function show(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $serial = (string) ($args['serial'] ?? '');
        $doc = $this->nbi->findBySerial($serial);

        if ($doc === null) {
            return $this->json($res, 404, [
                'error'  => 'not_found',
                'serial' => $serial,
            ]);
        }

        return $this->json($res, 200, $this->mapper->toApi($doc));
    }

    public function forceInform(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        return $this->phaseTwoStub($req, $res, $args, 'force_inform');
    }

    public function setWifi(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        return $this->phaseTwoStub($req, $res, $args, 'set_wifi');
    }

    public function reboot(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        return $this->phaseTwoStub($req, $res, $args, 'reboot');
    }

    /**
     * Common stub for Phase 2 endpoints. Records an audit row showing
     * the call was attempted but returns 501 until the GenieACS-side
     * provisions and parameter discovery are done.
     */
    private function phaseTwoStub(
        ServerRequestInterface $req,
        ResponseInterface $res,
        array $args,
        string $action,
    ): ResponseInterface {
        $serial = (string) ($args['serial'] ?? '');
        $body = (array) ($req->getParsedBody() ?? []);

        // Redact passphrase before logging.
        $loggable = $body;
        $fingerprint = null;
        if (isset($loggable['passphrase']) && $loggable['passphrase'] !== '') {
            $fingerprint = hash('sha256', (string) $loggable['passphrase']);
            $loggable['passphrase'] = '***';
        }

        $this->audit->log([
            'caller_ip'              => $req->getServerParams()['REMOTE_ADDR'] ?? null,
            'http_method'            => $req->getMethod(),
            'path'                   => $req->getUri()->getPath(),
            'serial_number'          => $serial,
            'action'                 => $action,
            'request_json'           => $loggable,
            'response_status'        => 501,
            'response_summary'       => 'Phase 2 not yet implemented',
            'passphrase_fingerprint' => $fingerprint,
        ]);

        return $this->json($res, 501, [
            'error'  => 'not_implemented',
            'action' => $action,
            'note'   => 'Phase 2 endpoint. Awaiting GenieACS provisions and parameter discovery.',
        ]);
    }

    private function json(ResponseInterface $res, int $status, array $payload): ResponseInterface
    {
        $res->getBody()->write(json_encode($payload));
        return $res
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
    }
}
