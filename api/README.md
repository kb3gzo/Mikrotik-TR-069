# bb-mikrotik API wrapper

Small PHP service that sits in front of GenieACS NBI. The bb-mikrotik UISP plugin is its only consumer in v1.

> **Status: skeleton.** Phase 1 read endpoint (`GET /v1/devices/{serial}`) is implemented. Phase 2 mutating endpoints are wired up but return 501 until the matching GenieACS provisions are in place and parameter discovery has confirmed paths on the actual MikroTik fleet.

## Architecture

See `../docs/api-design.md` for the design rationale. Short version:

```
UISP plugin (per-instance)  --HTTPS HMAC-->  bb-mikrotik wrapper  --HTTP-->  GenieACS NBI (127.0.0.1:7557)
                                                     |
                                                     +-->  MariaDB (audit log)
```

GenieACS NBI itself has no auth. The wrapper enforces auth, audits, and validates inputs so NBI can stay bound to localhost.

## Layout

```
api/
├── README.md                          — this file
├── composer.json
├── .env.example                       — env template
├── public/
│   └── index.php                      — Slim entrypoint (web root)
├── src/
│   ├── App.php                        — DI + routing
│   ├── Config.php                     — typed env loader
│   ├── Auth/
│   │   └── HmacAuth.php               — HMAC middleware
│   ├── GenieAcs/
│   │   ├── NbiClient.php              — Guzzle client around NBI
│   │   └── DeviceMapper.php           — flatten NBI doc → API response
│   ├── Audit/
│   │   └── AuditLogger.php            — append-only audit writer
│   └── Controllers/
│       ├── DeviceController.php       — /v1/devices/{serial}/*
│       └── AuditController.php        — /v1/audit
├── db/migrations/
│   └── 001_create_audit.sql           — MariaDB schema
└── deploy/
    ├── nginx-wrapper.conf             — nginx server block (port 8443)
    └── php-fpm-pool.conf              — dedicated php-fpm pool
```

## HMAC scheme

Every request to `/v1/*` must carry:

```
X-BB-Timestamp: <unix epoch seconds>
X-BB-Signature: <hex hmac_sha256>
```

Where the signature is HMAC-SHA256 of:

```
"<timestamp>\n<METHOD>\n<request-path>\n<sha256(body)>"
```

with `SHARED_SECRET` as the key. Including method, path, and body hash in the signed material prevents replay against a different endpoint and tamper of the body.

Timestamps must be within `HMAC_MAX_SKEW_SECONDS` of the wrapper's clock (default 300s) in either direction. The `bb-mikrotik` UISP plugin signs requests this way; if you build another consumer, match the scheme exactly.

## Endpoints (v1)

| Method | Path                                | Phase | Notes |
|---|---|---|---|
| GET    | `/healthz`                          | n/a   | No auth. For nginx upstream check. |
| GET    | `/v1/devices/{serial}`              | 1     | Returns flattened device state from GenieACS. |
| POST   | `/v1/devices/{serial}/inform`       | 2     | Force inform via NBI connection request. **Stub: 501.** |
| POST   | `/v1/devices/{serial}/wifi`         | 2     | `{ ssid?, passphrase? }` — pushes via `set-wifi` provision. **Stub: 501.** |
| POST   | `/v1/devices/{serial}/reboot`       | 2     | Reboot via TR-069. **Stub: 501.** |
| GET    | `/v1/audit?serial=&action=&limit=`  | 1     | Recent audit rows. |

Phase 2 stubs already record audit rows (with passphrase redacted to a SHA-256 fingerprint), so we'll have a record of attempted-but-not-yet-implemented calls during early plugin testing.

## Local install

```bash
cd api/
composer install
cp .env.example .env
$EDITOR .env                        # fill in SHARED_SECRET, DB creds
mysql -uroot < db/migrations/001_create_audit.sql
composer serve                       # http://127.0.0.1:8080
```

## Production install (on the ACS host)

1. Clone repo to `/opt/bb-mikrotik`.
2. `composer install --no-dev --optimize-autoloader`.
3. Copy `.env.example` to `.env`, fill in real values, `chmod 600 .env`.
4. Apply `db/migrations/001_create_audit.sql` (MariaDB).
5. Drop `deploy/php-fpm-pool.conf` into `/etc/php/8.1/fpm/pool.d/` and restart php-fpm.
6. Drop `deploy/nginx-wrapper.conf` into nginx (host or container), get a TLS cert, set the `allow` directives to the UISP host IPs.
7. Restart nginx, hit `https://acs:8443/healthz` to confirm.
8. Configure the UISP plugin with the wrapper URL + the same SHARED_SECRET.

## Open items

- Real Let's Encrypt cert for the wrapper port. Self-signed works while UISP is the only consumer.
- Phase 2 endpoints need: (a) the matching GenieACS provisions (`provisions/set-wifi*.js`, `provisions/reboot-device.js`), and (b) the controller methods replaced with real `NbiClient::queueTask` calls. The shape and audit logging is already in place.
- `NbiClient::findBySerial` queries `_deviceId._SerialNumber`. If parameter discovery shows MikroTiks expose serial only under `Device.DeviceInfo.SerialNumber` (TR-181) or `InternetGatewayDevice.DeviceInfo.SerialNumber` (TR-098) and not in the inform DeviceIdStruct, swap the query path here.
- `DeviceMapper::firstIp` returns the first non-loopback IPv4. May need a smarter "primary IP" rule if MikroTiks expose VPN/management addresses we don't want shown.
