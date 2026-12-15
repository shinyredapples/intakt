<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\RecentToolSteps;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\ToolStep;
use Intakt\Core\Build\Domain\TrustedBuildFigures;
use Intakt\Core\Build\Domain\UntrustedBuildFigures;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\GitStream;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(BuildJobObserver::class)]
#[UsesClass(BundleTrees::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(BuildObservation::class)]
#[UsesClass(TrustedBuildFigures::class)]
#[UsesClass(UntrustedBuildFigures::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(RecentToolSteps::class)]
#[UsesClass(ToolStep::class)]
final class BuildJobObserverTest extends TestCase
{
    private MockClock $clock;

    public function testTheUsageIsTheOneTheSessionLogReaderGaveAndCountsAsUntrusted(): void
    {
        $usage = SessionUsage::read(new BuildUsage(1200, 300, 100, 400));

        self::assertSame($usage, $this->observer()->observe(OutputFiles::of([]), $usage, sys_get_temp_dir())->untrusted->usage);
    }

    public function testTokenReportsTheDeveloperWroteInTheLogAreNotRead(): void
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

    public function testABundleThatNamesNoTipShowsNoContent(): void
    {
        self::assertSame('', $this->observed(['handback.bundle' => "# v2 git bundle\n\nPACK"])->untrusted->contentFingerprint);
    }

    public function testFailureLinesTheDeveloperWroteInTheLogAreNoFailingTests(): void
    {
        $log = "FAILURES!\n1) Tests\\SomeTest::testIt\nTests: 3, Assertions: 3, Failures: 1.\n";

        self::assertSame([], $this->observed(['build.log' => $log])->untrusted->failingTests);
    }

    public function testAJobThatEndedHasNoCheckRunning(): void
    {
        self::assertFalse($this->observed(['build.log' => "bin/check running\n"])->untrusted->checkRunning);
    }

    public function testTheActionsReportOfARunningJobGivesItsToolSteps(): void
    {
        $report = 'call '.str_repeat('a', 40)."\nresult ".str_repeat('b', 64)."\ncall ".str_repeat('c', 40)."\nerror ".str_repeat('d', 40)."\n";

        self::assertEquals([new ToolStep(str_repeat('a', 40), str_repeat('b', 64), false), new ToolStep(str_repeat('c', 40), str_repeat('d', 40), true)], $this->observedRunning([RunBuildJob::PROGRESS => "\nidle\n".$report])->untrusted->steps->steps);
    }

    public function testTheStepsAndTheRunningCommandOfOneReportAreReadTogether(): void
    {
        $untrusted = $this->observedRunning([RunBuildJob::PROGRESS => str_repeat('e', 40)."\nrunning\ncall ".str_repeat('a', 40)."\nresult ".str_repeat('b', 40)."\n"])->untrusted;

        self::assertEquals([str_repeat('e', 40), true, [new ToolStep(str_repeat('a', 40), str_repeat('b', 40), false)]], [$untrusted->contentFingerprint, $untrusted->checkRunning, $untrusted->steps->steps]);
    }

    public function testAnActionsReportOfTwelveLinesIsRead(): void
    {
        $report = str_repeat('call '.str_repeat('a', 40)."\nresult ".str_repeat('b', 40)."\n", 6);

        self::assertCount(6, $this->observedRunning([RunBuildJob::PROGRESS => "\nidle\n".$report])->untrusted->steps->steps);
    }

    #[TestWith(['thirteen lines', "call aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\ncall aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"])]
    #[TestWith(['an unknown kind', "call aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\noutput bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"])]
    #[TestWith(['a short fingerprint', "call aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"])]
    #[TestWith(['an uppercase fingerprint', "call AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\n"])]
    #[TestWith(['no final line break', "call aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"])]
    #[TestWith(['tool output', "call aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\nresult bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\nPASSED\n"])]
    public function testMalformedActionsInTheProgressReportShowNoStepsAndNoRunningCommand(string $form, string $report): void
    {
        $untrusted = $this->observedRunning([RunBuildJob::PROGRESS => "\nrunning\n".$report])->untrusted;

        self::assertSame([[], false], [$untrusted->steps->steps, $untrusted->checkRunning], $form);
    }

    public function testAProgressReportWithoutActionsShowsNoSteps(): void
    {
        self::assertSame([], $this->observedRunning([RunBuildJob::PROGRESS => "\nidle\n"])->untrusted->steps->steps);
    }

    public function testARunningJobWithoutAProgressReportShowsNoSteps(): void
    {
        self::assertSame([], $this->observedRunning([])->untrusted->steps->steps);
    }

    public function testAJobThatEndedShowsNoStepsWhateverItsProgressReportSays(): void
    {
        self::assertSame([], $this->observed([RunBuildJob::PROGRESS => "\nidle\ncall ".str_repeat('a', 40)."\nresult ".str_repeat('b', 40)."\n"])->untrusted->steps->steps);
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
        return $this->observer()->observe(OutputFiles::of($files), SessionUsage::withoutUsage(UsageReading::NotReported), sys_get_temp_dir());
    }

    /**
     * @param array<string, string> $files
     */
    private function observedRunning(array $files): BuildObservation
    {
        return $this->observer()->observeRunning(OutputFiles::of($files), SessionUsage::withoutUsage(UsageReading::NotReported), '');
    }

    private function observer(): BuildJobObserver
    {
        return new BuildJobObserver($this->clock, new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream()));
    }
}
