<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\CodexEffort;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexSettings;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\ConfinedClaudeCodeClient;
use Intakt\Core\Ai\Infrastructure\ConfinedCodexClient;
use Intakt\Core\Ai\Infrastructure\IsolatedClaudeCodeCli;
use Intakt\Core\Ai\Infrastructure\IsolatedCodexCli;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Tests\Core\Ai\Infrastructure\CodexLoginTest;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversNothing]
final class ResumeInterruptedStepsEndToEndTest extends KernelTestCase
{
    // The first run ends without a result because that is how a cut-off network looks to the CLI; the next one answers so the resume can finish.
    private const string FAKE_CLAUDE = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $home = getenv('HOME');
    $log = $home.'/runs.jsonl';
    $first = !is_file($log);
    file_put_contents($log, json_encode(['cwd' => getcwd(), 'home' => $home, 'arguments' => array_slice($argv, 1)]).PHP_EOL, FILE_APPEND);
    if ($first) {
        fwrite(STDERR, 'API Error: Connection error.'.PHP_EOL);
        exit(1);
    }
    echo json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'ok']), PHP_EOL;

    PHP_WRAP;

    // Cut off right after its thread started, because a network outage leaves the Codex CLI with its id out and no answer; the resume then answers on that thread.
    private const string FAKE_CODEX = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $home = getenv('HOME');
    $log = $home.'/runs.jsonl';
    $first = !is_file($log);
    file_put_contents($log, json_encode(['cwd' => getcwd(), 'home' => $home, 'arguments' => array_slice($argv, 1)]).PHP_EOL, FILE_APPEND);
    $id = '01a22db7-53bb-7533-8368-612b54b444d1';
    echo json_encode(['type' => 'thread.started', 'thread_id' => $id]), PHP_EOL;
    if ($first) {
        fwrite(STDERR, 'stream disconnected before completion: error sending request'.PHP_EOL);
        exit(1);
    }
    echo json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'ok']]), PHP_EOL;
    echo json_encode(['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]), PHP_EOL;

    PHP_WRAP;

    private RoundFixture $rounds;
    private ResumeFixture $task;
    private string $root;
    private string $path;

    public function testAnInterruptedClaudeCodeReviewerResumesItsStoredSessionOnceTheConnectivityCheckPasses(): void
    {
        $home = $this->root.'/home';
        $this->fakeCli('claude', self::FAKE_CLAUDE);
        $vendor = new CliVendor(new ConfinedClaudeCodeClient(new IsolatedClaudeCodeCli($home, 'login')), new ClaudeCode('sonnet'), new Account(Provider::ClaudeCode, Account::DEFAULT));

        [$cut, $resumed, $id] = $this->interruptAndResume($vendor, $home);

        self::assertSame($id, $this->valueOf('--session-id', $cut['arguments']));
        self::assertSame($id, $this->valueOf('--resume', $resumed['arguments']));
        self::assertNotContains('--session-id', $resumed['arguments']);
    }

    public function testAnInterruptedCodexReviewerResumesItsStoredSessionOnceTheConnectivityCheckPasses(): void
    {
        $home = $this->root.'/codex/homes/team';
        $this->fakeCli('codex', self::FAKE_CODEX);
        new Filesystem()->dumpFile($this->root.'/codex/logins/team/auth.json', CodexLoginTest::json('2026-11-01T00:00:00Z'));
        $logins = new CodexLogins($this->root.'/codex', new CodexTokenRefresh(new MockHttpClient(), new MockClock('2026-11-02 12:00:00', 'UTC')), new LockFactory(new InMemoryStore()));
        $client = new ConfinedCodexClient(new IsolatedCodexCli($logins, new CodexSettings('gpt-5.3-codex', CodexEffort::High), 'team'));

        [$cut, $resumed, $id] = $this->interruptAndResume(new CliVendor($client, new Codex('gpt-5.3-codex'), new Account(Provider::Codex, 'team')), $home);

        self::assertSame(['exec', '--json'], array_slice($cut['arguments'], 0, 2));
        self::assertNotContains('resume', $cut['arguments']);
        self::assertSame(['resume', $id, AgentSession::CONTINUE], array_slice($resumed['arguments'], -3));
    }

    protected function setUp(): void
    {
        $this->rounds = new RoundFixture(self::getContainer());
        $this->task = new ResumeFixture($this->rounds);
        $this->root = sys_get_temp_dir().'/intakt-resume-e2e-'.bin2hex(random_bytes(6));
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/bin:'.$this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        new Filesystem()->remove($this->root);
    }

    private function fakeCli(string $name, string $script): void
    {
        new Filesystem()->dumpFile($this->root.'/bin/'.$name, $script);
        chmod($this->root.'/bin/'.$name, 0o700);
    }

    /**
     * @return array{0: array{cwd: string, home: string, arguments: list<string>}, 1: array{cwd: string, home: string, arguments: list<string>}, 2: string}
     */
    private function interruptAndResume(CliVendor $vendor, string $home): array
    {
        $this->rounds->start(1);
        $first = $this->rounds->bus->messages[0];
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($first, $vendor);

        $stored = $this->rounds->reviewer($first->reviewerId);
        self::assertSame(ReviewerState::Interrupted, $stored->state());
        self::assertNotNull($stored->agentSessionId());
        self::assertFalse($stored->hasRestarted());
        $this->assertNothingCountedAsAFailure();

        $this->task->poll();
        self::assertCount(1, $this->runs($home), 'An offline check starts nothing.');

        $this->rounds->connectivity->answer = Reachability::Online;
        $before = $this->rounds->clock->now();
        $this->task->poll();
        self::assertSame([null, null], $this->rounds->bus->delays, 'The resume is queued without a delay.');
        $this->rounds->deliver($this->rounds->bus->messages[1], $vendor);

        [$cut, $resumed] = $this->runs($home);
        self::assertSame([$cut['cwd'], $cut['home']], [$resumed['cwd'], $resumed['home']]);
        self::assertEquals($before, $this->rounds->clock->now());
        $finished = $this->rounds->reviewer($first->reviewerId);
        self::assertSame(ReviewerState::Verdict, $finished->state());
        self::assertFalse($finished->hasRestarted());
        $this->assertNothingCountedAsAFailure();
        self::assertContains(LedgerEventKind::OutageEnded, $this->rounds->ledgerKinds());
        self::assertContains(LedgerEventKind::StepResumed, $this->rounds->ledgerKinds());

        return [$cut, $resumed, $stored->agentSessionId()];
    }

    // Read from their tables as well as the ledger, because FailedHeads also counts on the pending head and InstallWideFailures writes an item failure or the shared back-off hold without a ledger line.
    private function assertNothingCountedAsAFailure(): void
    {
        $connection = $this->rounds->entities->getConnection();
        $kinds = $this->rounds->ledgerKinds();
        self::assertNotContains(LedgerEventKind::ReviewerFailed, $kinds);
        self::assertNotContains(LedgerEventKind::HeadFailed, $kinds);
        self::assertNotContains(LedgerEventKind::HeadHandedOver, $kinds);
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM watcher_pending_head WHERE failures > 0'));
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM budget_item_failure'));
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM budget_shared_hold'));
        self::assertNull($this->rounds->reviewer($this->rounds->bus->messages[0]->reviewerId)->failure());
    }

    /**
     * @return list<array{cwd: string, home: string, arguments: list<string>}>
     */
    private function runs(string $home): array
    {
        $lines = file($home.'/runs.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        /** @var list<array{cwd: string, home: string, arguments: list<string>}> $runs */
        $runs = array_map(static fn (string $line): array => (array) json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

        return $runs;
    }

    /**
     * @param list<string> $arguments
     */
    private function valueOf(string $flag, array $arguments): string
    {
        $at = array_search($flag, $arguments, true);
        self::assertIsInt($at);

        return $arguments[$at + 1];
    }
}
