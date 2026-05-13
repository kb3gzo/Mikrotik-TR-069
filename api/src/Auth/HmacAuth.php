<?php

declare(strict_types=1);

namespace BB\Mikrotik\Auth;

use BB\Mikrotik\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * HMAC-based request auth.
 *
 * The plugin (or any other consumer) must send three headers:
 *
 *   X-BB-Timestamp: <unix epoch seconds>
 *   X-BB-Signature: <hex hmac_sha256>
 *
 * Where the signature is HMAC-SHA256 of:
 *
 *   "<timestamp>\n<METHOD>\n<request-path>\n<sha256(body)>"
 *
 * with the shared secret as the key. Including method, path, and body
 * hash in the signed material prevents replay against a different
 * endpoint and tamper of the body.
 *
 * Timestamps must be within HMAC_MAX_SKEW_SECONDS of the wrapper's
 * clock — both directions — to limit replay windows.
 */
final class HmacAuth implements MiddlewareInterface
{
    public function __construct(private readonly Config $config) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $tsHeader  = $request->getHeaderLine('X-BB-Timestamp');
        $sigHeader = $request->getHeaderLine('X-BB-Signature');

        if ($tsHeader === '' || $sigHeader === '') {
            return $this->unauthorized('missing X-BB-Timestamp or X-BB-Signature');
        }

        $ts = (int) $tsHeader;
        if ($ts === 0) {
            return $this->unauthorized('invalid X-BB-Timestamp');
        }

        $skew = abs(time() - $ts);
        if ($skew > $this->config->hmacMaxSkew) {
            return $this->unauthorized("timestamp skew {$skew}s exceeds {$this->config->hmacMaxSkew}s");
        }

        $method = strtoupper($request->getMethod());
        $path   = $request->getUri()->getPath();
        // Slim's BodyParsingMiddleware runs ahead of us and may have
        // advanced the stream pointer. Rewind both before and after we
        // read so route handlers (and parsedBody) still see the full
        // body.
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->getContents();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $bodyHash = hash('sha256', $body);
        $payload  = $ts . "\n" . $method . "\n" . $path . "\n" . $bodyHash;
        $expected = hash_hmac('sha256', $payload, $this->config->sharedSecret);

        // Constant-time compare to defeat timing oracles.
        if (!hash_equals($expected, $sigHeader)) {
            return $this->unauthorized('signature mismatch');
        }

        return $handler->handle($request);
    }

    private function unauthorized(string $reason): ResponseInterface
    {
        $res = new Response(401);
        $res->getBody()->write(json_encode([
            'error'  => 'unauthorized',
            'reason' => $reason,
        ]));
        return $res->withHeader('Content-Type', 'application/json');
    }
}
