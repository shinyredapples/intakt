<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TrustedBuildFigures;
use Intakt\Core\Build\Domain\UntrustedBuildFigures;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(BuildJobObserver::class)]
#[UsesClass(BuildObservation::class)]
#[UsesClass(TrustedBuildFigures::class)]
#[UsesClass(UntrustedBuildFigures::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(JobOutput::class)]
final class BuildJobObserverTest extends TestCase
{
    private const string TIP_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string TIP_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const string BASE = 'cccccccccccccccccccccccccccccccccccccccc';

    private MockClock $clock;

    public function testTheUsageIsTheOneTheSessionLogReaderGaveAndCountsAsUntrusted(): void
    {
        $usage = SessionUsage::read(new BuildUsage(1200, 300, 100, 400));

        self::assertSame($usage, new BuildJobObserver($this->clock)->observe(OutputFiles::of([]), $usage)->untrusted->usage);
    }

    public function testTokenReportsTheBuilderWroteInTheLogAreNotRead(): void
    {
        $log = '{"type":"result","usage":{"input_tokens":5000,"output_tokens":0}}'."\n";

        self::assertSame(UsageReading::NotReported, $this->observed(['build.log' => $log])->untrusted->usage->reading);
    }

    public function testTheObservationTimeIsTheClocksNow(): void
    {
        $this->clock->modify('+90 seconds');

        self::assertSame('2026-11-28T10:01:30+00:00', $this->observed([])->trusted->observedAt->format(DATE_ATOM));
    }

    public function testAJobWithoutABundleShowsNoContent(): void
    {
        self::assertSame('', $this->observed(['build.log' => "log\n"])->untrusted->contentFingerprint);
    }

    public function testANewCommitChangesTheContentFingerprint(): void
    {
        $first = $this->observed(['handback.bundle' => $this->bundle(self::TIP_A)])->untrusted->contentFingerprint;
        $second = $this->observed(['handback.bundle' => $this->bundle(self::TIP_B)])->untrusted->contentFingerprint;

        self::assertNotSame('', $first);
        self::assertNotSame($first, $second);
    }

    public function testTheSameTipsInAnotherPackGiveTheSameFingerprint(): void
    {
        $first = $this->observed(['handback.bundle' => $this->bundle(self::TIP_A, "PACK-1\n\nmore")])->untrusted->contentFingerprint;
        $second = $this->observed(['handback.bundle' => $this->bundle(self::TIP_A, 'PACK-2')])->untrusted->contentFingerprint;

        self::assertSame($first, $second);
    }

    public function testABundleThatNamesNoTipShowsNoContent(): void
    {
        self::assertSame('', $this->observed(['handback.bundle' => "# v2 git bundle\n\nPACK"])->untrusted->contentFingerprint);
    }

    public function testFailureLinesTheBuilderWroteInTheLogAreNoFailingTests(): void
    {
        $log = "FAILURES!\n1) Tests\\SomeTest::testIt\nTests: 3, Assertions: 3, Failures: 1.\n";

        self::assertSame([], $this->observed(['build.log' => $log])->untrusted->failingTests);
    }

    public function testAJobThatEndedHasNoCheckRunning(): void
    {
        self::assertFalse($this->observed(['build.log' => "bin/check running\n"])->untrusted->checkRunning);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-28 10:00:00 UTC');
    }

    /**
     * @param array<string, string> $files
     */
    private function observed(array $files): BuildObservation
    {
        return new BuildJobObserver($this->clock)->observe(OutputFiles::of($files), SessionUsage::withoutUsage(UsageReading::NotReported));
    }

    private function bundle(string $tip, string $pack = 'PACK'): string
    {
        return "# v2 git bundle\n-".self::BASE." base\n".$tip." refs/heads/task\n\n".$pack;
    }
}
