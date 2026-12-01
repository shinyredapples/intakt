<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Ai\Infrastructure\CodexEffort;
use Intakt\Core\Ai\Infrastructure\CodexLogin;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexSessionIdUnreadable;
use Intakt\Core\Ai\Infrastructure\CodexSettings;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\CompletedCodexTurn;
use Intakt\Core\Ai\Infrastructure\ConfinedCodexClient;
use Intakt\Core\Ai\Infrastructure\IsolatedCodexCli;
use Intakt\Core\Ai\Infrastructure\ResumedRun;
use Intakt\Core\Ai\Infrastructure\ResumingCodexClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Codex\Codex;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(ConfinedCodexClient::class)]
#[CoversClass(IsolatedCodexCli::class)]
#[CoversClass(ResumingCodexClient::class)]
#[CoversClass(ResumedRun::class)]
#[CoversClass(CodexSessionIdUnreadable::class)]
#[CoversClass(AgentSession::class)]
#[CoversClass(AgentSessionNotFound::class)]
#[UsesClass(CompletedCodexTurn::class)]
#[UsesClass(CodexEffort::class)]
#[UsesClass(CodexLogin::class)]
#[UsesClass(CodexLogins::class)]
#[UsesClass(CodexSettings::class)]
#[UsesClass(CodexTokenRefresh::class)]
final class CodexSessionTest extends TestCase
{
    private const string ACCOUNT = 'codex.team';

    // Recorded from a real `codex exec --json` run of the pinned CLI 0.171.0 with Intakt's flags and no model reachable, because the session id's event and field names must never be guessed.
    private const string CASSETTE = __DIR__.'/../../../Fixtures/Codex/first-run.jsonl';

    // Writes the recorded first event, keeps the session under HOME unless --ephemeral, waits for Intakt to store the id, and answers a resume of an unknown id with the CLI's own error text.
    private const string FAKE_CLI = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $arguments = array_slice($argv, 1);
    $home = getenv('HOME');
    $resume = array_search('resume', $arguments, true);
    if (false !== $resume) {
        $id = $arguments[$resume + 1];
        if (!is_file($home.'/sessions/'.$id)) {
            fwrite(STDERR, 'Error: thread/resume: thread/resume failed: no rollout found for thread id '.$id.' (code -32600)'.PHP_EOL);
            exit(1);
        }
        echo json_encode(['type' => 'thread.started', 'thread_id' => $id]), PHP_EOL;
    } else {
        echo __THREAD_STARTED__, PHP_EOL;
        $id = json_decode(__THREAD_STARTED__, true)['thread_id'];
        if (!in_array('--ephemeral', $arguments, true)) {
            @mkdir($home.'/sessions', 0o700, true);
            file_put_contents($home.'/sessions/'.$id, 'saved');
        }
    }
    for ($wait = 0; $wait < 200 && !is_file($home.'/recorded'); ++$wait) {
        usleep(10000);
    }
    $seen = ['cwd' => getcwd(), 'home' => $home, 'arguments' => $arguments, 'recordedWhileRunning' => is_file($home.'/recorded')];
    echo json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => json_encode($seen)]]), PHP_EOL;
    echo json_encode(['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]), PHP_EOL;

    PHP_WRAP;

    private string $root;

    private string $path;

    /** @var list<string> */
    private array $recorded = [];

    public function testTheSessionIdIsReadFromTheThreadStartedEventOfARecordedStream(): void
    {
        $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        self::assertSame(['01a22db7-53bb-7533-8368-612b54b444d1'], $this->recorded);
    }

    public function testTheSessionIdIsStoredWhileTheCliStillRuns(): void
    {
        $seen = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        self::assertTrue($seen['recordedWhileRunning']);
    }

    public function testAFirstRunThatStoresItsSessionAnswersInJsonAndKeepsTheSession(): void
    {
        $seen = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        self::assertSame(['exec', '--json'], array_slice($seen['arguments'], 0, 2));
        self::assertNotContains('--ephemeral', $seen['arguments']);
        self::assertNotContains('resume', $seen['arguments']);
    }

    public function testACallWithoutASessionStaysEphemeral(): void
    {
        new Filesystem()->dumpFile($this->home().'/recorded', '');

        $seen = $this->runOf();

        self::assertContains('--ephemeral', $seen['arguments']);
        self::assertSame([], $this->recorded);
    }

    public function testAResumeCarriesExecResumeWithTheStoredIdTheSameHomeAndTheSameOptions(): void
    {
        $first = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        $resumed = $this->runOf([AgentSession::OPTION => AgentSession::resuming($this->recorded[0], self::ACCOUNT, $this->recording(...))]);

        self::assertSame(['resume', $this->recorded[0], AgentSession::CONTINUE], array_slice($resumed['arguments'], -3));
        self::assertSame(array_slice($first['arguments'], 0, -1), array_slice($resumed['arguments'], 0, -3));
        self::assertSame([$first['cwd'], $first['home']], [$resumed['cwd'], $resumed['home']]);
    }

    public function testNoCommandTheClientBuildsPicksTheNewestSessionOrForksOne(): void
    {
        $first = $this->runOf([AgentSession::OPTION => $this->firstRun()]);
        $resumed = $this->runOf([AgentSession::OPTION => AgentSession::resuming($this->recorded[0], self::ACCOUNT, $this->recording(...))]);
        $without = $this->runOf();

        foreach ([$first, $resumed, $without] as $run) {
            self::assertSame([], array_values(array_intersect(['--last', '--continue', '--fork-session', 'fork'], $run['arguments'])));
        }
    }

    public function testAResumeOfASessionTheCliCannotFindFailsAsAGoneSession(): void
    {
        $this->expectException(AgentSessionNotFound::class);

        $this->runOf([AgentSession::OPTION => AgentSession::resuming('0199aaaa-0000-7000-8000-000000000000', self::ACCOUNT, $this->recording(...))]);
    }

    public function testAThreadIdThatIsNoUuidFailsTheCallInsteadOfBeingStored(): void
    {
        $this->fakeStartingWith('{"type":"thread.started","thread_id":"../../elsewhere"}');

        try {
            $this->runOf([AgentSession::OPTION => $this->firstRun()]);
            self::fail('A thread id that is no UUID was accepted.');
        } catch (CodexSessionIdUnreadable) {
        }

        self::assertSame([], $this->recorded);
    }

    public function testATurnThatCompletesWithoutTheThreadStartedEventFailsInsteadOfLeavingNoSession(): void
    {
        $this->fakeStartingWith('{"type":"turn.started","thread_id":"01a22db7-53bb-7533-8368-612b54b444d1"}');

        try {
            $this->runOf([AgentSession::OPTION => $this->firstRun()]);
            self::fail('A turn without its session id was accepted.');
        } catch (CodexSessionIdUnreadable) {
        }

        self::assertSame([], $this->recorded);
    }

    // The CLI ends its output before it exits, so the exit is forced to come last here and the call must wait for it.
    public function testACliThatEndsItsOutputBeforeItExitsIsJudgedByItsExit(): void
    {
        $this->fakeStartingWith('{"type":"turn.started","thread_id":"01a22db7-53bb-7533-8368-612b54b444d1"}', 'fclose(STDOUT); fclose(STDERR); usleep(500000);');

        $this->expectException(CodexSessionIdUnreadable::class);

        $this->runOf([AgentSession::OPTION => $this->firstRun()]);
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-codex-session-'.bin2hex(random_bytes(6));
        $this->fakeStartingWith(trim((string) strtok((string) file_get_contents(self::CASSETTE), PHP_EOL)));
        new Filesystem()->dumpFile($this->root.'/codex/logins/team/auth.json', CodexLoginTest::json('2026-11-01T00:00:00Z'));
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/bin:'.$this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        new Filesystem()->remove($this->root);
    }

    private function fakeStartingWith(string $event, string $end = ''): void
    {
        new Filesystem()->dumpFile($this->root.'/bin/codex', str_replace('__THREAD_STARTED__', var_export($event, true), self::FAKE_CLI).$end);
        chmod($this->root.'/bin/codex', 0o700);
    }

    private function firstRun(): AgentSession
    {
        return AgentSession::startedInto($this->recording(...));
    }

    private function recording(string $id): void
    {
        $this->recorded[] = $id;
        new Filesystem()->dumpFile($this->home().'/recorded', $id);
    }

    private function home(): string
    {
        return $this->root.'/codex/homes/team';
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{cwd: string, home: string, arguments: list<string>, recordedWhileRunning: bool}
     */
    private function runOf(array $options = []): array
    {
        $logins = new CodexLogins($this->root.'/codex', new CodexTokenRefresh(new MockHttpClient(), new MockClock('2026-11-02 12:00:00', 'UTC')), new LockFactory(new InMemoryStore()));
        $client = new ConfinedCodexClient(new IsolatedCodexCli($logins, new CodexSettings('gpt-5.3-codex', CodexEffort::High), 'team'));
        $data = $client->request(new Codex('gpt-5.3-codex'), ['prompt' => 'Review the change.', 'system_prompt' => 'You review.'], $options)->getData();
        $item = $data['item'] ?? null;
        self::assertIsArray($item);
        $text = $item['text'] ?? null;
        self::assertIsString($text);

        /** @var array{cwd: string, home: string, arguments: list<string>, recordedWhileRunning: bool} $seen */
        $seen = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

        return $seen;
    }
}
