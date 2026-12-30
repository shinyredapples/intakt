<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
#[UsesClass(HoldReason::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobResult::class)]
final class BuildJobOutcomeTest extends TestCase
{
    private const string TEXT = 'Needs outside change: a release of the tool';

    public function testAJobThatEndedOnItsOwnWithoutACommitHoldsOnTheMarker(): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::NoCommits, pullRequestText: self::TEXT);

        self::assertSame(HoldReason::OutsideChange, $outcome->holdIn(new Rework([], null, '')));
    }

    public function testAJobWithAStopCauseHoldsNothing(): void
    {
        $outcome = new BuildJobOutcome(
            BuildVerdict::NoCommits,
            pullRequestText: self::TEXT,
            stopCause: BuildStopCause::NoProgress,
        );

        self::assertNull($outcome->holdIn(new Rework([], null, '')));
    }

    public function testAJobThatBuiltHoldsNothing(): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::Built, pullRequestText: self::TEXT);

        self::assertNull($outcome->holdIn(new Rework([], null, '')));
    }

    #[TestWith([BuildVerdict::NoCommits])]
    #[TestWith([BuildVerdict::NoPullRequestText])]
    public function testAJobThatEndedUnfinishedAtALimitNamesTheLimitAsItsFailure(BuildVerdict $verdict): void
    {
        self::assertSame(BuildJobOutcome::AT_A_LIMIT, new BuildJobOutcome($verdict)->limitedBy(new AccountLimit(null, ''))->failure());
        self::assertSame($verdict->reason(), new BuildJobOutcome($verdict)->limitedBy(null)->failure());
    }

    #[TestWith([BuildVerdict::NoCommits])]
    #[TestWith([BuildVerdict::NoPullRequestText])]
    #[TestWith([BuildVerdict::MemoryKilled])]
    public function testARejectedLoginAfterAPushNamesTheEarlierLimitAndHowTheLastSessionEnded(BuildVerdict $verdict): void
    {
        $outcome = new BuildJobOutcome($verdict)->withTheLoginAnswerOf($this->resultWithLoginRejected(true))->pushedAt(str_repeat('a', 40));

        self::assertSame('the build stopped at a usage limit of the account it ran on and pushed its commits, then the vendor rejected the login of the next account, whose session ended with: '.$verdict->reason(), $outcome->failure());
    }

    #[TestWith([true, null], 'a rejected login in a run that pushed nothing')]
    #[TestWith([false, 'a'], 'a session after a push whose login was accepted')]
    public function testAFailureNamesNoEarlierLimitWithoutBothARejectedLoginAndAPush(bool $rejected, ?string $pushed): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::NoCommits)->withTheLoginAnswerOf($this->resultWithLoginRejected($rejected));

        self::assertSame(BuildVerdict::NoCommits->reason(), (null === $pushed ? $outcome : $outcome->pushedAt($pushed))->failure());
    }

    #[TestWith([true], 'the fresh login is rejected too')]
    #[TestWith([false], 'the session with the fresh login ends by itself')]
    public function testASessionOnAFreshLoginNamesTheCommitsTheRejectedOnePushed(bool $rejectedAgain): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::NoCommits)->withTheLoginAnswerOf($this->resultWithLoginRejected($rejectedAgain))->onAFreshLogin();

        self::assertSame(BuildVerdict::NoCommits->reason(), $outcome->failure());
        self::assertSame('the vendor rejected the login the build ran on and its commits are pushed, then the session with the refreshed login ended with: '.BuildVerdict::NoCommits->reason(), $outcome->pushedAt('a')->failure());
        self::assertSame(BuildJobOutcome::AT_A_LIMIT, $outcome->pushedAt('a')->limitedBy(new AccountLimit(null, ''))->failure());
    }

    public function testWorkThatCannotBeHandedOnNamesTheRejectionUnlessALimitStoppedIt(): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::NoPullRequestText)->withTheLoginAnswerOf($this->resultWithLoginRejected(true))->notHandedOn('the branch moved');

        self::assertSame('the vendor rejected the login the build ran on, and its work could not be handed on: the branch moved', $outcome->failure());
        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: the branch moved', $outcome->limitedBy(new AccountLimit(null, ''))->failure());
    }

    public function testABuildThatFinishedAfterARejectionHasNoFailure(): void
    {
        self::assertNull(new BuildJobOutcome(BuildVerdict::Built)->withTheLoginAnswerOf($this->resultWithLoginRejected(true))->pushedAt('a')->failure());
    }

    #[TestWith([BuildVerdict::Built, null, null], 'a job that built')]
    #[TestWith([BuildVerdict::NoCommits, null, self::TEXT], 'a job that wrote its text')]
    #[TestWith([BuildVerdict::NoCommits, BuildStopCause::NoProgress, null], 'a job the orchestrator stopped')]
    #[TestWith([BuildVerdict::MemoryKilled, null, null], 'a killed job')]
    public function testAJobThatEndedForAnotherReasonDidNotStopAtTheLimit(BuildVerdict $verdict, ?BuildStopCause $cause, ?string $text): void
    {
        $outcome = new BuildJobOutcome(
            $verdict,
            pullRequestText: $text,
            stopCause: $cause,
        )->limitedBy(new AccountLimit(null, ''));

        self::assertFalse($outcome->stoppedAtALimit());
        self::assertSame($outcome->built() ? null : $verdict->reason(), $outcome->failure());
    }

    private function resultWithLoginRejected(bool $rejected): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 1), new JobOutput(), loginRejected: $rejected);
    }
}
