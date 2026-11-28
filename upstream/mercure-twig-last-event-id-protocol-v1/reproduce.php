<?php

declare(strict_types=1);

use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Twig\MercureExtension;

$hub = new Hub('https://localhost/.well-known/mercure', new StaticTokenProvider('token'), protocolVersion: ProtocolVersion::V1);
$url = new MercureExtension(new HubRegistry($hub))->mercure(['dashboard/history'], ['lastEventId' => 'urn:uuid:1']);
echo $url, PHP_EOL;

parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

// A protocol 1.0 hub reads the replay cursor only from the Last-Event-ID header or the last_event_id query parameter, so an address without the latter replays nothing.
if (!isset($query['last_event_id'])) {
    echo 'the address of a protocol 1.0 hub has no last_event_id', PHP_EOL;

    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
