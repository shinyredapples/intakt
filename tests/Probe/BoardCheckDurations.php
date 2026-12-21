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
new Dotenv()->bootEnv($root.'/.env');

$migrated = new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--quiet'], $root);
$migrated->mustRun();

$kernel = new Kernel('test', false);
$kernel->boot();
$ledger = $kernel->getContainer()->get('test.service_container')->get(Ledger::class);
$port = $_SERVER['DASHBOARD_PORT'] ?? null;

if (!is_string($port)) {
    throw new RuntimeException('DASHBOARD_PORT is not set.');
}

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

$response = HttpClient::create()->request('GET', getenv('INTAKT_INSTANCE_URL').'/', ['headers' => ['Host' => 'localhost:'.$port]]);
$line = new Crawler($response->getContent(false))->filter('#status-line');

echo 'GET / '.$response->getStatusCode().PHP_EOL;
echo 'status line: '.preg_replace('/\s+/', ' ', trim($line->text())).PHP_EOL;
foreach ($line->filter('.check-time') as $time) {
    echo 'check time: '.$time->textContent.PHP_EOL;
}
