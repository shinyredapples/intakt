<?php

declare(strict_types=1);

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Kernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

// Run through bin/instance, because only a booted instance serves the board from the install's scratch SQLite database the durations are recorded in.
require dirname(__DIR__, 2).'/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$instanceUrl = getenv('INTAKT_INSTANCE_URL');
$database = getenv('DATABASE_URL');

// Checked before .env loads and before any migration, so running this file outside bin/instance never touches the developer's configured database.
if (!is_string($instanceUrl) || '' === $instanceUrl) {
    throw new RuntimeException('INTAKT_INSTANCE_URL is not set: run this through bin/instance.');
}
if (!is_string($database) || !str_starts_with($database, 'sqlite:///')) {
    throw new RuntimeException('DATABASE_URL is not the scratch SQLite database of bin/instance.');
}

new Dotenv()->bootEnv($root.'/.env');
$port = $_SERVER['DASHBOARD_PORT'] ?? null;

if (!is_string($port) || '' === $port) {
    throw new RuntimeException('DASHBOARD_PORT is not set.');
}

$migrated = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--quiet'], $root);
$migrated->mustRun();

$kernel = new Kernel('test', false);
$kernel->boot();
$ledger = $kernel->getContainer()->get('test.service_container')->get(Ledger::class);

$measured = [
    [LedgerEventKind::MainCheckMeasured, ['project' => 'alpha', 'run' => 11, 'completed_at' => '2026-12-21T08:00:00+00:00', 'seconds' => 1104]],
    [LedgerEventKind::MainCheckMeasured, ['project' => 'alpha', 'run' => 12, 'completed_at' => '2026-12-21T09:00:00+00:00', 'seconds' => 1187]],
    [LedgerEventKind::PullRequestCheckMeasured, ['project' => 'alpha', 'change' => 'https://github.com/acme/widget/pull/7', 'run' => 13, 'completed_at' => '2026-12-21T10:00:00+00:00', 'seconds' => 842]],
    [LedgerEventKind::PullRequestCheckMeasured, ['project' => 'alpha', 'change' => 'https://github.com/acme/widget/pull/8', 'run' => 14, 'completed_at' => '2026-12-21T09:30:00+00:00', 'seconds' => 45]],
];

foreach ($measured as [$kind, $payload]) {
    if (!$ledger->append(new LedgerEvent($kind, (string) json_encode($payload + ['attempt' => 1, 'head' => str_repeat('a', 40)])))->succeeded()) {
        throw new RuntimeException('The ledger refused '.$kind->value.'.');
    }
    echo 'recorded '.$kind->value.' '.json_encode($payload).PHP_EOL;
}

$response = HttpClient::create()->request('GET', $instanceUrl.'/', ['headers' => ['Host' => 'localhost:'.$port]]);
$line = new Crawler($response->getContent(false))->filter('#status-line');

echo 'GET / '.$response->getStatusCode().PHP_EOL;
echo 'status line: '.preg_replace('/\s+/', ' ', trim($line->text())).PHP_EOL;
foreach ($line->filter('.check-time') as $time) {
    echo 'check time: '.$time->textContent.PHP_EOL;
}
