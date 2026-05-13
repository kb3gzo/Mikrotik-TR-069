<?php
/**
 * Entry point for the bb-mikrotik API wrapper.
 *
 * Sits in front of GenieACS NBI on the ACS host. Consumed by the
 * bb-mikrotik UISP plugin. See api/README.md for setup, deployment,
 * and the HMAC auth scheme.
 */

declare(strict_types=1);

use BB\Mikrotik\App;

require __DIR__ . '/../vendor/autoload.php';

App::create()->run();
