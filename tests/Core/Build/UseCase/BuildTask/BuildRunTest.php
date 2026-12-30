<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildModelChange;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionModel;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildRun::class)]
#[CoversClass(EndedStep::class)]
#[CoversClass(BuildTaskRequest::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(PullRequestHead::class)]
#[UsesClass(Rework::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BuildVerdict::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(BuildModelChange::class)]
#[UsesClass(SessionModel::class)]
final class BuildRunTest extends TestCase
{
    private const string RUN = '0b6f3a52-6c1e-4d0f-9a43-8d2b7e1f5c90';

    #[TestWith([BuildStopCause::NoProgress, 'no_progress', 'no_progress'])]
    #[TestWith([BuildStopCause::RunawayCeiling, 'runaway_ceiling', 'ceiling'])]
    #[TestWith([BuildStopCause::PerTaskTotal, 'per_task_total', 'ceiling'])]
    public function testTheStepPayloadNamesAStopCauseByItsEnumValue(BuildStopCause $cause, string $value, string $outcomeCause): void
    {
        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::of(BuildStep::BuildJob, null, $cause));

        self::assertSame('{"project":"alpha","task":"7","run":"'.self::RUN.'","step":"build_job","outcome":"passed","failure":null,"stop_cause":"'.$value.'","cause":"'.$outcomeCause.'","usage":null}', $payload);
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

    public function testTheStepPayloadOfABuildJobThatChangedItsVendorNamesBothModelsOfTheChange(): void
    {
        $change = new BuildModelChange(new SessionModel(Provider::ClaudeCode, 'claude-haiku-5-5', Tier::Light), new SessionModel(Provider::Codex, 'gpt-6.3-astra', Tier::Standard));
        $job = new BuildJobOutcome(BuildVerdict::Built, modelChanges: [$change]);

        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(null, $job));

        self::assertStringEndsWith(',"usage":null,"model_changes":[{"from":{"provider":"claude_code","model":"claude-haiku-5-5","tier":"light"},"to":{"provider":"codex","model":"gpt-6.3-astra","tier":"standard"}}]}', $payload);
    }

    public function testAReworkClonesTheHeadItsParkedQuestionBelongsTo(): void
    {
        $accepted = new PullRequestHead(new ChangeId('https://github.com/acme/alpha/pull/3'), new CommitId(str_repeat('a', 40)));
        $request = new BuildTaskRequest('alpha', 7, 'remote', 'feat/task-7', 'clone', 'image', $accepted);

        $cloned = $request->cloned();
        $run = BuildRun::reworking($request, new Rework([], null, 'text', [], []));

        self::assertInstanceOf(BranchHead::class, $cloned);
        self::assertSame(['feat/task-7', str_repeat('a', 40)], [$cloned->branch, $cloned->commit]);
        self::assertSame($accepted, $run->pullRequestHead);
    }

    public function testAQuestionAfterAHandOffBelongsToTheHeadTheRunPushedAndOtherwiseToTheOneItStartedFrom(): void
    {
        $accepted = new PullRequestHead(new ChangeId('https://github.com/acme/alpha/pull/3'), new CommitId(str_repeat('a', 40)));
        $rework = new BuildRun('alpha', 7, self::RUN, new Rework([], null, 'text'), $accepted);
        $asked = new BuildJobOutcome(BuildVerdict::Asked);

        self::assertEquals(new PullRequestHead($accepted->change, new CommitId(str_repeat('b', 40))), $rework->pullRequestHeadAfter($asked->pushedAt(str_repeat('b', 40))));
        self::assertSame([$accepted, $accepted], [$rework->pullRequestHeadAfter($asked), $rework->pullRequestHeadAfter(null)]);
        self::assertNull(new BuildRun('alpha', 7, self::RUN)->pullRequestHeadAfter($asked->pushedAt(str_repeat('b', 40))));
    }

    public function testAFirstBuildClonesTheBranchWhereverItIsAndParksWithoutAHead(): void
    {
        $request = new BuildTaskRequest('alpha', 7, 'remote', 'feat/task-7', 'clone', 'image');

        self::assertSame('feat/task-7', $request->cloned());
        self::assertNull(BuildRun::startedFor($request)->pullRequestHead);
    }

    public function testTheStepPayloadOfABuildJobWhoseLogWasRefusedNamesWhy(): void
    {
        $job = new BuildJobOutcome(BuildVerdict::Built, usage: SessionUsage::withoutUsage(UsageReading::TooLarge));

        $payload = new BuildRun('alpha', 7, self::RUN)->stepPayload(EndedStep::ofBuildJob(null, $job));

        self::assertStringEndsWith('"outcome":"passed","failure":null,"stop_cause":null,"usage":{"reading":"too_large","input_tokens":null,"output_tokens":null,"cache_read_input_tokens":null,"cache_creation_input_tokens":null}}', $payload);
    }
}
