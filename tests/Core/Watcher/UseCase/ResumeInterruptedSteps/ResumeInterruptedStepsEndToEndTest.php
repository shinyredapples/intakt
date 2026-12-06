<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;

#[Group('persistence')]
#[CoversNothing]
final class ResumeInterruptedStepsEndToEndTest extends KernelTestCase
{
    // The first run ends without a result because that is how a cut-off network looks to the CLI; the next one answers so the resume can finish.
    private const string FAKE_CLI = <<<'PHP_WRAP'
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

    private RoundFixture $rounds;
    private ResumeFixture $task;
    private string $root;
    private string $path;

    public function testAnInterruptedReviewerResumesItsStoredSessionOnceTheConnectivityCheckPasses(): void
    {
        $this->rounds->start(1);
        $first = $this->rounds->bus->messages[0];
        $vendor = new CliVendor($this->root.'/home');
        $this->rounds->connectivity->answer = Reachability::Offline;

        $this->rounds->deliver($first, $vendor);

        $stored = $this->rounds->reviewer($first->reviewerId);
        self::assertSame(ReviewerState::Interrupted, $stored->state());
        self::assertNotNull($stored->agentSessionId());
        self::assertNull($stored->failure());
        self::assertFalse($stored->hasRestarted());

        $this->task->poll();
        self::assertCount(1, $this->runs(), 'An offline check starts nothing.');

        $this->rounds->connectivity->answer = Reachability::Online;
        $before = $this->rounds->clock->now();
        $this->task->poll();
        $this->rounds->deliver($this->rounds->bus->messages[1], $vendor);

        [$cut, $resumed] = $this->runs();
        $id = $stored->agentSessionId();
        self::assertSame($id, $this->valueOf('--session-id', $cut['arguments']));
        self::assertSame($id, $this->valueOf('--resume', $resumed['arguments']));
        self::assertNotContains('--session-id', $resumed['arguments']);
        self::assertSame([$cut['cwd'], $cut['home']], [$resumed['cwd'], $resumed['home']]);
        self::assertEquals($before, $this->rounds->clock->now());

        $finished = $this->rounds->reviewer($first->reviewerId);
        self::assertSame(ReviewerState::Verdict, $finished->state());
        self::assertFalse($finished->hasRestarted());
        self::assertNull($finished->failure());
        $kinds = $this->rounds->ledgerKinds();
        self::assertNotContains(LedgerEventKind::ReviewerFailed, $kinds);
        self::assertNotContains(LedgerEventKind::HeadFailed, $kinds);
        self::assertNotContains(LedgerEventKind::HeadHandedOver, $kinds);
        self::assertContains(LedgerEventKind::OutageEnded, $kinds);
        self::assertContains(LedgerEventKind::StepResumed, $kinds);
    }

    protected function setUp(): void
    {
        $this->rounds = new RoundFixture(self::getContainer());
        $this->task = new ResumeFixture($this->rounds);
        $this->root = sys_get_temp_dir().'/intakt-resume-e2e-'.bin2hex(random_bytes(6));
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

    /**
     * @return list<array{cwd: string, home: string, arguments: list<string>}>
     */
    private function runs(): array
    {
        $lines = file($this->root.'/home/runs.jsonl', FILE_IGNORE_NEW_LINES);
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
