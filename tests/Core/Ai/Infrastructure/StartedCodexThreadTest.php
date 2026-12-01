<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Infrastructure\CodexSessionIdUnreadable;
use Intakt\Core\Ai\Infrastructure\StartedCodexThread;
use Intakt\Tests\Core\Ai\Infrastructure\Fixtures\HeldProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

#[CoversClass(StartedCodexThread::class)]
#[UsesClass(AgentSession::class)]
#[UsesClass(CodexSessionIdUnreadable::class)]
final class StartedCodexThreadTest extends TestCase
{
    private const string ID = '01a22db7-53bb-7533-8368-612b54b444d1';

    private const string STARTED = "echo '{\"type\":\"thread.started\",\"thread_id\":\"".self::ID."\"}'";

    private const string OUTPUT_ENDS = "echo '{\"type\":\"turn.completed\"}'; exec >&- 2>&-";

    // Bounded, so that a run whose check never releases it ends by itself.
    private const string HELD = 'tries=0; while [ ! -e "$HOLD" ] && [ $tries -lt 1000 ]; do sleep 0.01; tries=$((tries + 1)); done';

    private string $hold;

    /** @var list<string> */
    private array $recorded = [];

    // Held until the exit check was seen to find it running, because a run that has exited by then hides a check that does not wait.
    public function testARunThatExitsOnlyAfterItsExitWasCheckedFailsWithoutASessionId(): void
    {
        $run = $this->held(self::OUTPUT_ENDS.'; '.self::HELD);
        $refused = null;

        try {
            new StartedCodexThread($run)->recordInto($this->session());
        } catch (CodexSessionIdUnreadable $unreadable) {
            $refused = $unreadable;
        }

        self::assertFileExists($this->hold);
        self::assertInstanceOf(CodexSessionIdUnreadable::class, $refused);
        self::assertSame([], $this->recorded);
    }

    public function testARunThatFailsAfterItsExitWasCheckedIsLeftToTheBridge(): void
    {
        $run = $this->held(self::OUTPUT_ENDS.'; '.self::HELD.'; exit 3');

        new StartedCodexThread($run)->recordInto($this->session());

        self::assertFileExists($this->hold);
        self::assertSame([3, []], [$run->wait(), $this->recorded]);
    }

    public function testARunKilledAfterItsExitWasCheckedStillReportsItsSignalToTheBridge(): void
    {
        $run = $this->held(self::OUTPUT_ENDS.'; '.self::HELD.'; kill -KILL $$');

        new StartedCodexThread($run)->recordInto($this->session());
        $this->expectException(ProcessSignaledException::class);

        $run->wait();
    }

    public function testARunThatEndsItsOutputAndNeverExitsIsStoppedAtItsTimeout(): void
    {
        $run = $this->started(self::OUTPUT_ENDS.'; exec sleep 30');
        $run->setTimeout(0.3);

        $this->assertStoppedAt(ProcessTimedOutException::TYPE_GENERAL, $run);
    }

    public function testARunThatEndsItsOutputAndNeverExitsIsStoppedAtItsIdleTimeout(): void
    {
        $run = $this->started(self::OUTPUT_ENDS.'; exec sleep 30');
        $run->setTimeout(null)->setIdleTimeout(0.3);

        $this->assertStoppedAt(ProcessTimedOutException::TYPE_IDLE, $run);
    }

    public function testAnEventThatArrivesWhileOtherOutputDoesIsRecordedAndTheRestOfTheOutputIsKept(): void
    {
        $run = $this->started("echo '{\"type\":\"warning\"}'; sleep 0.1; ".self::STARTED."; sleep 0.1; echo '{\"type\":\"turn.completed\"}'");

        new StartedCodexThread($run)->recordInto($this->session());

        self::assertSame([self::ID], $this->recorded);
        self::assertSame(0, $run->wait());
        self::assertStringEndsWith('{"type":"turn.completed"}'.PHP_EOL, $run->getOutput());
    }

    // Read before the wait, as Process::start() reads at its end, because a quiet run then gives a wait for more output nothing to check.
    public function testAnEventThatWasReadBeforeTheWaitIsRecordedWhileTheRunStaysQuiet(): void
    {
        $run = $this->started(self::STARTED.'; exec sleep 30');
        $run->setTimeout(5);
        $clock = new MonotonicClock();

        while (!str_contains($run->getOutput(), self::ID)) {
            $run->checkTimeout();
            $clock->sleep(0.001);
        }

        try {
            new StartedCodexThread($run)->recordInto($this->session());

            self::assertTrue($run->isRunning());
        } finally {
            $run->stop(0);
        }

        self::assertSame([self::ID], $this->recorded);
    }

    protected function setUp(): void
    {
        $this->hold = sys_get_temp_dir().'/intakt-codex-hold-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->hold);
    }

    private function held(string $script): HeldProcess
    {
        $run = new HeldProcess(['sh', '-c', $script], null, ['HOLD' => $this->hold]);
        $run->releasedBy($this->hold)->start();

        return $run;
    }

    private function started(string $script): Process
    {
        $run = new Process(['sh', '-c', $script]);
        $run->start();

        return $run;
    }

    private function session(): AgentSession
    {
        return AgentSession::startedInto(function (string $id): void {
            $this->recorded[] = $id;
        });
    }

    private function assertStoppedAt(int $type, Process $run): void
    {
        $timedOut = null;

        try {
            new StartedCodexThread($run)->recordInto($this->session());
        } catch (ProcessTimedOutException $caught) {
            $timedOut = $caught;
        }

        self::assertSame(ProcessTimedOutException::TYPE_GENERAL === $type, $timedOut?->isGeneralTimeout());
        self::assertFalse($run->isRunning());
        self::assertSame([], $this->recorded);
    }
}
