<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Maintainer decision of 2026-11-13 on #2017: an install without a container engine keeps reviewing in its own process, and only one with an engine reviews in a job.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ContainerEngine::class)]
#[CoversClass(JobReview::class)]
#[CoversClass(JobReviews::class)]
#[CoversClass(ReviewJobFailed::class)]
#[UsesClass(FailureInWords::class)]
#[UsesClass(CommitId::class)]
final class ReviewInJobOrInProcessTest extends KernelTestCase
{
    public function testAnInstallWithoutAContainerEngineReviewsInItsOwnProcess(): void
    {
        $vendor = $this->reviewedOn(new RoundFixture(self::getContainer()));

        self::assertSame([null], $vendor->jobs);
    }

    public function testAnInstallWithAContainerEngineReviewsInAJobAtTheRoundsHead(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));

        $vendor = $this->reviewedOn($fixture);

        $reviewer = $fixture->reviewer($fixture->bus->messages[0]->reviewerId);
        self::assertCount(1, $vendor->jobs);
        self::assertEquals($reviewer->round()->identity()->commits->head, $vendor->jobs[0]?->head);
        self::assertSame($reviewer->roleName(), $vendor->jobs[0]?->reviewer);
    }

    public function testAnEngineIntaktDoesNotKnowRecordsTheReviewerAsFailed(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('podman'));

        $vendor = $this->reviewedOn($fixture);

        self::assertSame(0, $vendor->calls);
        self::assertSame(ReviewerState::Failed, $fixture->reviewer($fixture->bus->messages[0]->reviewerId)->state());
    }

    public function testAReviewInAJobEndsWithTheVerdictItsReviewerGave(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));

        $this->reviewedOn($fixture);

        self::assertSame(ReviewerState::Verdict, $fixture->reviewer($fixture->bus->messages[0]->reviewerId)->state());
    }

    public function testAJobThatRunsOutOfTimeFailsTheReviewerWithWordsNamingIt(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));
        $fixture->start(1);
        $fixture->deliver($fixture->bus->messages[0], new VerdictPerRole(failure: new ReviewJobFailed('The review job ran out of time.', 'the review job ran out of time')));

        $reviewer = $fixture->reviewer($fixture->bus->messages[0]->reviewerId);
        self::assertSame([ReviewerState::Failed, 'the review job ran out of time'], [$reviewer->state(), new FailureInWords()->of((string) $reviewer->failure())]);
    }

    public function testAFailedJobIsAFailedReviewerEvenWhileTheNetworkReadsOffline(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));
        $fixture->start(1);
        $fixture->connectivity->answer = Reachability::Offline;
        $fixture->deliver($fixture->bus->messages[0], new VerdictPerRole(failure: new ReviewJobFailed('exit 1', 'the reviewer\'s CLI claude_code exited with 1')));

        self::assertSame(ReviewerState::Failed, $fixture->reviewer($fixture->bus->messages[0]->reviewerId)->state());
    }

    private function reviewedOn(RoundFixture $fixture): VerdictPerRole
    {
        $fixture->start(1);
        $vendor = new VerdictPerRole();
        $fixture->deliver($fixture->bus->messages[0], $vendor);

        return $vendor;
    }
}
