<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\CodexEffort;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexPlatformFactory;
use Intakt\Core\Ai\Infrastructure\CodexSettings;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\IsolatedCodexCli;
use Intakt\Core\Ai\Infrastructure\ProjectModelCatalog;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\Infrastructure\VerdictStepAgent;
use Intakt\Core\Review\Infrastructure\VerdictStepPrompt;
use Intakt\Kernel;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Core\Ai\Infrastructure\CodexLoginTest;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Uid\Uuid;

// Run through bin/probe, because only a booted instance gives the install's scratch SQLite database the round and its reviewers' verdicts are stored in.
require dirname(__DIR__, 2).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$now = '2026-11-02 12:00:00.000 UTC';
$model = 'gpt-5.3-codex';
$projects = ['alpha' => ['tiers' => ['standard' => ['provider' => 'codex', 'model' => $model]]]];
$root = sys_get_temp_dir().'/intakt-codex-cut-'.bin2hex(random_bytes(6));
$files = new Filesystem();
$files->dumpFile($root.'/codex/logins/team/auth.json', CodexLoginTest::json('2026-11-01T00:00:00Z'));
putenv('PATH='.$root.'/bin:'.getenv('PATH'));

// The same review server for every round, because the CLI is scripted and never connects to it; only its name and file tool decide which reads count.
$servers = new class implements ReviewServerAccesses {
    public function forRound(Uuid $round): ReviewServerAccess
    {
        return new ReviewServerAccess('intakt-review', 'http://localhost:7780/mcp/review', 'round-credential', new ReviewTools('read_file', 'list_directory', 'search_files'));
    }
};

$vendor = static function () use ($projects, $now, $root, $model, $container, $servers): SymfonyAiVendor {
    $ledger = new InMemoryLedger();
    $clock = new MockClock($now);
    $resolver = new ConfiguredTierResolver($projects, []);
    $cooldowns = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, $ledger, new NullLogger(), StoredSerializerFactory::create(), ['codex' => ['team']]);
    $logins = new CodexLogins($root.'/codex', new CodexTokenRefresh(new MockHttpClient(), $clock), new LockFactory(new InMemoryStore()));
    $codex = new CodexPlatformFactory(ScriptedReviewer::in($container)->dispatcher)->create(new IsolatedCodexCli($logins, new CodexSettings($model, CodexEffort::High), 'team'), new ProjectModelCatalog($projects)->models(Provider::Codex));
    $accounts = new AccountFailoverPlatform(Provider::Codex, ['team' => $codex], $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
    $platforms = new ServiceLocator([Provider::Codex->value => static fn (): PlatformInterface => $accounts]);
    $reviewer = new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks($ledger, new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests($ledger, new LedgerPayloads(StoredSerializerFactory::create())))));
    $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

    return new SymfonyAiVendor(new TierPlatform($resolver, $platforms, $cooldowns, new NullLogger(), $clock), $resolver, $reviewer, new VerdictStepAgent(new VerdictStepPrompt(new Fence())), new UsageLedger($ledger, $clock, new NullLogger(), StoredSerializerFactory::create()), $limit, $clock, $servers);
};

// Two files, the second named only past the prompt's 100000-byte ceiling, so a reviewer that reads only what the prompt shows misses it.
$first = "diff --git a/src/a.php b/src/a.php\n--- a/src/a.php\n+++ b/src/a.php\n@@ -1 +1,9001 @@\n-<?php echo 0;\n+<?php echo 1;\n".str_repeat("+// filler line\n", 9_000);
$diff = $first."diff --git a/src/b.php b/src/b.php\n--- a/src/b.php\n+++ b/src/b.php\n@@ -1 +1 @@\n-<?php echo 0;\n+<?php echo 2;\n";
echo 'diff: '.strlen($diff).' bytes, changed files src/a.php and src/b.php'.PHP_EOL;

// The head's src/a.php for each case, because the review server answers a file over 100000 bytes only in part, and such a read must not count.
$small = "<?php echo 1;\n";
$cases = [
    'every changed file read (src/a.php, src/b.php)' => ['review-server-all-files', $small],
    'src/b.php skipped (src/a.php read twice, src/b.php only searched)' => ['review-server-skipped-file', $small],
    'every changed file read, but src/a.php is 100001 bytes at the head' => ['review-server-all-files', str_repeat('x', 100_001)],
];

foreach ($cases as $name => [$recording, $first]) {
    $files->dumpFile($root.'/head/src/a.php', $first);
    $files->dumpFile($root.'/head/src/b.php', "<?php echo 2;\n");
    // Without the recordings' resolved ids, because a first round has no open finding to resolve.
    $session = str_replace('\"resolved\":[\"F1\",\"F2\"]', '\"resolved\":[]', (string) file_get_contents(__DIR__.'/../Plugin/SymfonyAiVendor/Fixtures/codex/'.$recording.'.jsonl'));
    $files->dumpFile($root.'/'.$recording.'.jsonl', $session);
    $files->dumpFile($root.'/bin/codex', sprintf("#!/bin/sh\ncat '%s'\n", $root.'/'.$recording.'.jsonl'));
    chmod($root.'/bin/codex', 0o700);

    $fixture = new RoundFixture($container, checkoutRoot: $root.'/head');
    $roundId = $fixture->startWithDiffAtHead('codex-cut', str_repeat('a', 40), $diff);
    foreach ($fixture->bus->messages as $message) {
        $fixture->deliver($message, $vendor());
    }

    echo $name.PHP_EOL;
    $connection = $container->get('doctrine')->getConnection();
    assert($connection instanceof Connection);
    $rows = $connection->fetchAllAssociative('SELECT state, verdict, failure FROM round_reviewer WHERE round_id = ? ORDER BY role_name', [Uuid::fromString($roundId)->toBinary()]);
    foreach ($rows as $row) {
        if (!is_string($row['verdict'])) {
            echo '  reviewer state: '.json_encode($row['state']).', failure: '.json_encode($row['failure']).PHP_EOL;

            continue;
        }

        $verdict = json_decode($row['verdict'], true, 32, JSON_THROW_ON_ERROR);
        assert(is_array($verdict) && is_array($verdict['findings']));
        echo '  reviewer state: '.json_encode($row['state']).', verdict: '.json_encode($verdict['verdict']).', finding ids: '.json_encode(array_column($verdict['findings'], 'id')).PHP_EOL;
    }
}

$files->remove($root);
