<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Closure;
use Doctrine\DBAL\Connection;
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
use Intakt\Core\Ai\Infrastructure\ResumedRun;
use Intakt\Core\Ai\Infrastructure\ResumingCodexClient;
use Intakt\Core\Ai\Infrastructure\StartedCodexThread;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\InterruptedReviewers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Core\Ai\Infrastructure\CodexLoginTest;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;

// Steps called in a fixed order, because a resume depends on the order of the CLI's end, the probes and the poll, and repeated runs would only find that order by chance; real clients run fake CLIs, so the command a resume starts is the one an install starts.
#[Group('persistence')]
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(InterruptedReviewers::class)]
#[CoversClass(IsolatedClaudeCodeCli::class)]
#[CoversClass(IsolatedCodexCli::class)]
#[CoversClass(ResumingCodexClient::class)]
#[UsesClass(ReviewerLeases::class)]
#[UsesClass(ConfinedClaudeCodeClient::class)]
#[UsesClass(ConfinedCodexClient::class)]
#[UsesClass(ResumedRun::class)]
#[UsesClass(StartedCodexThread::class)]
#[UsesClass(AgentSession::class)]
final class ResumeInTheSameSessionTest extends KernelTestCase
{
    // Recorded from a real `codex exec --json` run of the pinned CLI, so the first run reports the session id the way the CLI does.
    private const string CODEX_CASSETTE = __DIR__.'/../../../../Fixtures/Codex/first-run.jsonl';
    private const string CODEX_THREAD = '01a22db7-53bb-7533-8368-612b54b444d1';

    // Logs every start under HOME; a first run keeps its session, waits for the test's signal that the network is gone, and ends without a result, and a resume of a kept session answers.
    private const string FAKE_CLAUDE = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $arguments = array_slice($argv, 1);
    $home = getenv('HOME');
    @mkdir($home.'/sessions', 0o700, true);
    file_put_contents($home.'/starts.jsonl', json_encode(['cwd' => getcwd(), 'home' => $home, 'arguments' => $arguments]).PHP_EOL, FILE_APPEND);
    $resume = array_search('--resume', $arguments, true);
    if (false === $resume) {
        file_put_contents($home.'/sessions/'.$arguments[array_search('--session-id', $arguments, true) + 1], 'saved');
    for ($waited = 0; !is_file(__DIR__.'/../offline'); ++$waited) {
        if ($waited > 200) {
            fwrite(STDERR, 'The test never signaled the outage.'.PHP_EOL);
            exit(2);
        }
        usleep(50000);
    }
        fwrite(STDERR, 'API Error: Connection error.'.PHP_EOL);
        exit(1);
    }
    if (!is_file($home.'/sessions/'.$arguments[$resume + 1])) {
        fwrite(STDERR, 'No conversation found with session ID: '.$arguments[$resume + 1].PHP_EOL);
        exit(1);
    }
    echo json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Approved.']), PHP_EOL;

    PHP_WRAP;

    // Waits for the same signal, so the outage always comes before the CLI's end; writes the recorded first event before it ends, because the Codex client reads the session id from that event while the CLI runs.
    private const string FAKE_CODEX = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $arguments = array_slice($argv, 1);
    $home = getenv('HOME');
    @mkdir($home.'/sessions', 0o700, true);
    file_put_contents($home.'/starts.jsonl', json_encode(['cwd' => getcwd(), 'home' => $home, 'arguments' => $arguments]).PHP_EOL, FILE_APPEND);
    $resume = array_search('resume', $arguments, true);
    if (false === $resume) {
        echo __THREAD_STARTED__, PHP_EOL;
        file_put_contents($home.'/sessions/'.json_decode(__THREAD_STARTED__, true)['thread_id'], 'saved');
    for ($waited = 0; !is_file(__DIR__.'/../offline'); ++$waited) {
        if ($waited > 200) {
            fwrite(STDERR, 'The test never signaled the outage.'.PHP_EOL);
            exit(2);
        }
        usleep(50000);
    }
        fwrite(STDERR, 'stream disconnected before completion'.PHP_EOL);
        exit(1);
    }
    $id = $arguments[$resume + 1];
    if (!is_file($home.'/sessions/'.$id)) {
        fwrite(STDERR, 'Error: thread/resume: thread/resume failed: no rollout found for thread id '.$id.' (code -32600)'.PHP_EOL);
        exit(1);
    }
    echo json_encode(['type' => 'thread.started', 'thread_id' => $id]), PHP_EOL;
    echo json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'Approved.']]), PHP_EOL;
    echo json_encode(['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]), PHP_EOL;

    PHP_WRAP;

    private RoundFixture $fixture;

    private string $root;

    private string $path;

    /**
     * @return iterable<string, array{string}>
     */
    public static function clis(): iterable
    {
        yield 'Claude Code' => ['claude'];
        yield 'Codex' => ['codex'];
    }

    #[DataProvider('clis')]
    public function testAStepInterruptedWhileOfflineWritesNoFailedHeadAndNoInstallWideFailure(string $cli): void
    {
        $id = $this->interruptOneReviewer($cli);

        $stored = $this->fixture->reviewer($id);
        self::assertSame(ReviewerState::Interrupted, $stored->state());
        self::assertNull($stored->failure());
        self::assertContains(LedgerEventKind::OutageBegan, $this->fixture->ledgerKinds());
        $this->assertNothingCountsAsAFailure();
    }

    #[DataProvider('clis')]
    public function testTheFirstPassingCheckStartsTheCliOnceMoreWithTheStoredSessionInTheSameDirectoryAndHome(string $cli): void
    {
        $id = $this->interruptOneReviewer($cli);
        $session = $this->fixture->reviewer($id)->agentSessionId();
        $this->poll();
        self::assertCount(1, $this->fixture->bus->messages);
        self::assertCount(1, $this->starts($cli));

        $this->resume($cli);

        self::assertCount(2, $this->starts($cli));
        [$first, $resumed] = $this->starts($cli);
        self::assertSame([$first['cwd'], $first['home']], [$resumed['cwd'], $resumed['home']]);
        self::assertSame($session, $this->valueOf('claude' === $cli ? '--resume' : 'resume', $resumed['arguments']));
        self::assertSame(AgentSession::CONTINUE, array_last($resumed['arguments']));
        self::assertSame('claude' === $cli ? $this->valueOf('--session-id', $first['arguments']) : self::CODEX_THREAD, $session);
    }

    #[DataProvider('clis')]
    public function testAResumedStepCountsNoFailureAndAppliesNoBackOff(string $cli): void
    {
        $id = $this->interruptOneReviewer($cli);

        $this->resume($cli);

        $stored = $this->fixture->reviewer($id);
        self::assertNull($stored->failure());
        self::assertFalse($stored->hasRestarted());
        self::assertSame(1, $stored->interruptions());
        self::assertSame([null, null], $this->fixture->bus->delays);
        $this->assertNothingCountsAsAFailure();
    }

    #[DataProvider('clis')]
    public function testAResumedStepFinishesNormallyWithItsVerdict(string $cli): void
    {
        $id = $this->interruptOneReviewer($cli);
        $before = $this->fixture->clock->now();

        $this->resume($cli);

        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($id)->state());
        self::assertSame([LedgerEventKind::OutageEnded, LedgerEventKind::StepResumed, LedgerEventKind::VerdictReceived], array_values(array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $kind): bool => in_array($kind, [LedgerEventKind::OutageEnded, LedgerEventKind::StepResumed, LedgerEventKind::VerdictReceived], true))));
        self::assertEquals($before, $this->fixture->clock->now());
    }

    #[DataProvider('clis')]
    public function testAFirstRunOfTheFakeCliEndsOnlyAfterTheSignalOfTheOutage(string $cli): void
    {
        $process = new Process([$this->root.'/bin/'.$cli, 'claude' === $cli ? '--session-id' : 'exec', 'thread'], $this->root, ['HOME' => $this->root.'/probe-home'], timeout: 20);
        $process->start();
        usleep(300_000);
        self::assertTrue($process->isRunning());

        new Filesystem()->dumpFile($this->root.'/offline', 'offline');
        $process->wait();

        self::assertSame(1, $process->getExitCode());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->root = sys_get_temp_dir().'/intakt-resume-session-'.bin2hex(random_bytes(6));
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/bin/claude', self::FAKE_CLAUDE);
        $filesystem->dumpFile($this->root.'/bin/codex', str_replace('__THREAD_STARTED__', var_export(trim((string) strtok((string) file_get_contents(self::CODEX_CASSETTE), PHP_EOL)), true), self::FAKE_CODEX));
        $filesystem->chmod([$this->root.'/bin/claude', $this->root.'/bin/codex'], 0o700);
        $filesystem->dumpFile($this->root.'/codex/logins/team/auth.json', CodexLoginTest::json('2026-11-01T00:00:00Z'));
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/bin:'.$this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    // The network goes while the CLI runs, so the step ends without a result after the probes already fail.
    private function interruptOneReviewer(string $cli): string
    {
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, $this->agent($cli, function (): void {
            $this->fixture->connectivity->answer = Reachability::Offline;
            new Filesystem()->dumpFile($this->root.'/offline', 'offline');
        }));

        return $message->reviewerId;
    }

    /**
     * @param Closure(): void $whileRunning
     */
    private function agent(string $cli, Closure $whileRunning): CommandLineAgent
    {
        if ('claude' === $cli) {
            return new CommandLineAgent(new ConfinedClaudeCodeClient(new IsolatedClaudeCodeCli($this->homeOf($cli), 'login'), self::createStub(Redactor::class)), new ClaudeCode('sonnet'), new Account(Provider::ClaudeCode, Account::DEFAULT), $whileRunning);
        }

        $logins = new CodexLogins($this->root.'/codex', new CodexTokenRefresh(new MockHttpClient(), new MockClock('2026-11-02 12:00:00', 'UTC')), new LockFactory(new InMemoryStore()));

        return new CommandLineAgent(new ConfinedCodexClient(new IsolatedCodexCli($logins, new CodexSettings('gpt-5.3-codex', CodexEffort::High), 'team')), new Codex('gpt-5.3-codex'), new Account(Provider::Codex, 'team'), $whileRunning);
    }

    private function homeOf(string $cli): string
    {
        return 'claude' === $cli ? $this->root.'/home' : $this->root.'/codex/homes/team';
    }

    // The install-wide tables too, because FailedHeads hands a head's failure on to InstallWideFailures, which writes there and not to the ledger.
    private function assertNothingCountsAsAFailure(): void
    {
        $connection = $this->fixture->entities->getConnection();

        foreach ([LedgerEventKind::HeadFailed, LedgerEventKind::HeadHandedOver, LedgerEventKind::ReviewerFailed] as $failure) {
            self::assertNotContains($failure, $this->fixture->ledgerKinds());
        }

        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM budget_item_failure'));
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM budget_shared_hold'));
    }

    private function poll(): void
    {
        $container = self::getContainer();
        $handler = new ResumeInterruptedStepsHandler(
            new WatcherLedger($container->get(Ledger::class)),
            new InterruptedReviewers($this->fixture->entities, $this->fixture->bus),
            $this->fixture->connectivity,
            new LockFactory(new InMemoryStore()),
            $container->get(Connection::class),
            $this->fixture->clock,
        );

        $handler();
    }

    /**
     * @return list<array{cwd: string, home: string, arguments: list<string>}>
     */
    private function starts(string $cli): array
    {
        $lines = file($this->homeOf($cli).'/starts.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        /** @var list<array{cwd: string, home: string, arguments: list<string>}> $starts */
        $starts = array_map(static fn (string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

        return $starts;
    }

    private function resume(string $cli): void
    {
        $this->fixture->connectivity->answer = Reachability::Online;
        $this->poll();
        self::assertCount(2, $this->fixture->bus->messages);
        $this->fixture->deliver($this->fixture->bus->messages[1], $this->agent($cli, static function (): void {}));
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
