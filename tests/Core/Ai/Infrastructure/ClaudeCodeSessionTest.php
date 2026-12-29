<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Intakt\Core\Ai\Infrastructure\ConfinedClaudeCodeClient;
use Intakt\Core\Ai\Infrastructure\FinishedProcessResult;
use Intakt\Core\Ai\Infrastructure\IsolatedClaudeCodeCli;
use Intakt\Core\Ai\Infrastructure\ResumedRun;
use Intakt\Core\Platform\Contract\Redactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ConfinedClaudeCodeClient::class)]
#[CoversClass(IsolatedClaudeCodeCli::class)]
#[CoversClass(ResumedRun::class)]
#[CoversClass(FinishedProcessResult::class)]
#[CoversClass(AgentSession::class)]
#[CoversClass(AgentSessionNotFound::class)]
final class ClaudeCodeSessionTest extends TestCase
{
    private const string ACCOUNT = 'claude_code.default';

    // Keeps a session file under HOME the way the CLI does unless told not to, and answers a resume of an unknown id with the CLI's own error text.
    private const string FAKE_CLI = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $arguments = array_slice($argv, 1);
    $home = getenv('HOME');
    $resume = array_search('--resume', $arguments, true);
    if (false !== $resume) {
        $id = $arguments[$resume + 1];
        if (!is_file($home.'/sessions/'.$id)) {
            fwrite(STDERR, 'No conversation found with session ID: '.$id.PHP_EOL);
            exit(1);
        }
        if ('broken' === file_get_contents($home.'/sessions/'.$id)) {
            fwrite(STDERR, 'API Error: Connection error.'.PHP_EOL);
            exit(1);
        }
    }
    $started = array_search('--session-id', $arguments, true);
    if (false !== $started && !in_array('--no-session-persistence', $arguments, true)) {
        @mkdir($home.'/sessions', 0o700, true);
        file_put_contents($home.'/sessions/'.$arguments[$started + 1], 'saved');
    }
    file_put_contents($home.'/started', 'yes');
    echo json_encode(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => json_encode(['cwd' => getcwd(), 'home' => $home, 'arguments' => $arguments])]), PHP_EOL;

    PHP_WRAP;

    private string $root;

    private string $path;

    /** @var list<string> */
    private array $recorded = [];

    private ?bool $startedBeforeRecord = null;

    public function testAFirstRunCarriesTheSessionIdItStoredBeforeTheCliStarted(): void
    {
        $seen = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        self::assertCount(1, $this->recorded);
        self::assertTrue(Uuid::isValid($this->recorded[0]));
        self::assertSame($this->recorded[0], $this->valueOf('--session-id', $seen['arguments']));
        self::assertFalse($this->startedBeforeRecord);
    }

    public function testAFirstRunThatStoresItsSessionKeepsItSoItCanBeResumed(): void
    {
        $seen = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        self::assertNotContains('--no-session-persistence', $seen['arguments']);
        self::assertFileExists($this->home().'/sessions/'.$this->recorded[0]);
    }

    public function testACallWithoutASessionKeepsSessionPersistenceOffAndStartsNoSessionOfItsOwn(): void
    {
        $seen = $this->runOf();

        self::assertContains('--no-session-persistence', $seen['arguments']);
        self::assertSame([], array_values(array_intersect(['--session-id', '--resume'], $seen['arguments'])));
    }

    public function testAResumeCarriesTheStoredIdWithTheSameWorkingDirectoryAndHome(): void
    {
        $first = $this->runOf([AgentSession::OPTION => $this->firstRun()]);

        $resumed = $this->runOf([AgentSession::OPTION => AgentSession::resuming($this->recorded[0], self::ACCOUNT, $this->recording(...))]);

        self::assertSame($this->recorded[0], $this->valueOf('--resume', $resumed['arguments']));
        self::assertSame([$first['cwd'], $first['home']], [$resumed['cwd'], $resumed['home']]);
        self::assertSame(AgentSession::CONTINUE, array_last($resumed['arguments']));
        self::assertNotContains('--session-id', $resumed['arguments']);
        self::assertNotContains('--no-session-persistence', $resumed['arguments']);
        self::assertCount(1, $this->recorded);
    }

    public function testNoCommandTheClientBuildsPicksTheNewestSessionOrForksOne(): void
    {
        $first = $this->runOf([AgentSession::OPTION => $this->firstRun()]);
        $resumed = $this->runOf([AgentSession::OPTION => AgentSession::resuming($this->recorded[0], self::ACCOUNT, $this->recording(...))]);
        $without = $this->runOf();

        foreach ([$first, $resumed, $without] as $run) {
            self::assertSame([], array_values(array_intersect(['--continue', '-c', '--last', '--fork-session'], $run['arguments'])));
        }
    }

    public function testAResumeOfASessionTheCliCannotFindFailsAsAGoneSession(): void
    {
        $this->expectException(AgentSessionNotFound::class);

        $this->runOf([AgentSession::OPTION => AgentSession::resuming(Uuid::v4()->toRfc4122(), self::ACCOUNT, $this->recording(...))]);
    }

    public function testAResumeThatFailsForAnotherReasonStaysACutOffRun(): void
    {
        $id = Uuid::v4()->toRfc4122();
        new Filesystem()->dumpFile($this->home().'/sessions/'.$id, 'broken');

        $this->expectException(IncompleteStreamException::class);

        $this->runOf([AgentSession::OPTION => AgentSession::resuming($id, self::ACCOUNT, $this->recording(...))]);
    }

    public function testAFirstRunThatFailsIsNoGoneSessionEvenWithTheSameErrorText(): void
    {
        new Filesystem()->dumpFile($this->root.'/bin/claude', "#!/bin/sh\necho 'No conversation found with session ID: x' >&2\nexit 1\n");
        chmod($this->root.'/bin/claude', 0o700);

        $this->expectException(IncompleteStreamException::class);

        $this->runOf([AgentSession::OPTION => $this->firstRun()]);
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-claude-session-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->root.'/bin/claude', self::FAKE_CLI);
        chmod($this->root.'/bin/claude', 0o700);
        $this->path = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/bin:'.$this->path);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        new Filesystem()->remove($this->root);
    }

    private function firstRun(): AgentSession
    {
        return AgentSession::startedInto($this->recording(...));
    }

    private function recording(string $id): void
    {
        $this->startedBeforeRecord ??= is_file($this->home().'/started');
        $this->recorded[] = $id;
    }

    private function home(): string
    {
        return $this->root.'/home';
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{cwd: string, home: string, arguments: list<string>}
     */
    private function runOf(array $options = []): array
    {
        $client = new ConfinedClaudeCodeClient(new IsolatedClaudeCodeCli($this->home(), 'login'), self::createStub(Redactor::class));
        $data = $client->request(new ClaudeCode('sonnet'), ['prompt' => 'Review the change.', 'system_prompt' => 'You review.'], $options)->getData();
        $text = $data['result'] ?? null;
        self::assertIsString($text);

        /** @var array{cwd: string, home: string, arguments: list<string>} $seen */
        $seen = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

        return $seen;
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
