<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Plugin\Forge\Contract\ChangeId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildRun::class)]
#[CoversClass(EndedStep::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BuildVerdict::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(BuildStopCause::class)]
final class BuildRunTest extends TestCase
{
    private const string RUN = '0b6f3a52-6c1e-4d0f-9a43-8d2b7e1f5c90';

    #[TestWith([BuildStopCause::NoProgress, 'no_progress'])]
    #[TestWith([BuildStopCause::RunawayCeiling, 'runaway_ceiling'])]
    #[TestWith([BuildStopCause::PerTaskTotal, 'per_task_total'])]
    public function testTheStepPayloadNamesAStopCauseByItsEnumValue(BuildStopCause $cause, string $value): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::BuildJob, null, $cause));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"passed","failure":null,"stop_cause":"'.$value.'","usage":null}', $payload);
    }

    public function testTheStepPayloadOfAStepThatWasNotStoppedHoldsANullStopCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::Mirror, 'the mirror failed'));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"mirror","outcome":"failed","failure":"the mirror failed","stop_cause":null,"usage":null}', $payload);
    }

    public function testAPassedPullRequestStepRecordsThePullRequestItOpened(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/3')));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"pull_request","outcome":"passed","failure":null,"stop_cause":null,"usage":null,"change":"https:\/\/github.com\/acme\/alpha\/pull\/3"}', $payload);
    }

    public function testAPassedPushStepRecordsTheBranchAndHeadItPushed(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPush('feat/task-7', str_repeat('a', 40)));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"push","outcome":"passed","failure":null,"stop_cause":null,"usage":null,"next":"pull_request","branch":"feat\/task-7","head":"'.str_repeat('a', 40).'"}', $payload);
    }

    public function testAFailedPushStepRecordsNoBranch(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::Push, 'the remote refused the push'));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"push","outcome":"failed","failure":"the remote refused the push","stop_cause":null,"usage":null}', $payload);
    }

    public function testAFailedPullRequestStepRecordsNoPullRequest(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::PullRequest, 'the forge refused the pull request'));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"pull_request","outcome":"failed","failure":"the forge refused the pull request","stop_cause":null,"usage":null}', $payload);
    }

    public function testThePrePushStepOfACheckJobThatRanRecordsTheJobsSeconds(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPrePushCheck(new PrePushResult('the check failed (exit code 1)', null, 250)));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"pre_push_check","outcome":"failed","failure":"the check failed (exit code 1)","stop_cause":null,"usage":null,"check_seconds":250}', $payload);
    }

    public function testThePrePushStepOfACheckThatStartedNoJobRecordsNoSeconds(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPrePushCheck(new PrePushResult('mirror refresh failed', null)));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"pre_push_check","outcome":"failed","failure":"mirror refresh failed","stop_cause":null,"usage":null}', $payload);
    }

    public function testAnAskedStepKeepsItsOutcomeWithoutAFailureOrStopCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Asked, null, null));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"asked","failure":null,"stop_cause":null,"usage":null}', $payload);
    }

    public function testTheStepPayloadOfABuildJobNamesItsStopCauseAndEachCountOfItsUsage(): void
    {
        $job = new BuildJobOutcome(
            BuildVerdict::NoCommits,
            stopCause: BuildStopCause::NoProgress,
            usage: SessionUsage::read(new BuildUsage(1, 2, 3, 4)),
        );

        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(BuildVerdict::NoCommits->reason(), $job));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"failed","failure":"'.BuildVerdict::NoCommits->reason().'","stop_cause":"no_progress","cause":"no_progress","usage":{"reading":"read","input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}', $payload);
    }

    #[TestWith([BuildStopCause::NoProgress, 'no_progress'])]
    #[TestWith([BuildStopCause::RunawayCeiling, 'ceiling'])]
    #[TestWith([BuildStopCause::PerTaskTotal, 'ceiling'])]
    public function testAFailedBuildJobThatWasStoppedRecordsTheCauseOfItsStop(BuildStopCause $stop, string $cause): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(BuildVerdict::NoCommits->reason(), new BuildJobOutcome(BuildVerdict::NoCommits, stopCause: $stop)));

        self::assertSame($cause, $this->causeIn($payload));
    }

    public function testABuildJobWhoseEndFailedAfterAStopRecordsTheCauseOfItsStop(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::BuildJob, 'the end of the build job could not be read', BuildStopCause::RunawayCeiling));

        self::assertSame('ceiling', $this->causeIn($payload));
    }

    public function testABuildJobThatBuiltAfterAStopRecordsNoCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(null, new BuildJobOutcome(BuildVerdict::Built, stopCause: BuildStopCause::NoProgress)));

        self::assertNull($this->causeIn($payload));
    }

    public function testABuildJobThatBuiltAfterAStopButFailedAfterwardsKeepsItsStopCauseAndRecordsNoCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::failedAfterBuildJob('the parked question could not be cleared', new BuildJobOutcome(BuildVerdict::Built, stopCause: BuildStopCause::RunawayCeiling)));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"failed","failure":"the parked question could not be cleared","stop_cause":"runaway_ceiling","usage":null}', $payload);
    }

    #[TestWith([OutcomeCause::FailedChecks, 'failed_checks'])]
    #[TestWith([OutcomeCause::Conflict, 'conflict'])]
    public function testAFailedPrePushCheckRecordsTheCauseItNamed(OutcomeCause $cause, string $value): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPrePushCheck(new PrePushResult('the check failed (exit code 1)', null, 250, $cause)));

        self::assertSame($value, $this->causeIn($payload));
    }

    public function testAPrePushCheckThatNamedNoCauseRecordsNone(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofPrePushCheck(new PrePushResult('mirror refresh failed', null)));

        self::assertNull($this->causeIn($payload));
    }

    public function testAStepThatFailedForACauseRecordsItAfterTheStopCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::failedFor(BuildStep::Push, 'the branch conflicts with main', OutcomeCause::Conflict));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"push","outcome":"failed","failure":"the branch conflicts with main","stop_cause":null,"cause":"conflict","usage":null}', $payload);
    }

    public function testAnAskedStepRecordsTheQuestionCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::asked(new BuildJobOutcome(BuildVerdict::NoCommits, stopCause: BuildStopCause::NoProgress)));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"asked","failure":null,"stop_cause":"no_progress","cause":"question","usage":null}', $payload);
    }

    public function testAStepThatFailedForNoneOfTheCausesRecordsNoCause(): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::Clone, 'the clone failed'));

        self::assertNull($this->causeIn($payload));
    }

    public function testTheStepPayloadOfABuildJobWhoseLogWasRefusedNamesWhy(): void
    {
        $job = new BuildJobOutcome(BuildVerdict::Built, usage: SessionUsage::withoutUsage(UsageReading::TooLarge));

        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(null, $job));

        self::assertStringEndsWith('"outcome":"passed","failure":null,"stop_cause":null,"usage":{"reading":"too_large","input_tokens":null,"output_tokens":null,"cache_read_input_tokens":null,"cache_creation_input_tokens":null}}', $payload);
    }

    private function causeIn(string $payload): mixed
    {
        $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded['cause'] ?? null;
    }
}
