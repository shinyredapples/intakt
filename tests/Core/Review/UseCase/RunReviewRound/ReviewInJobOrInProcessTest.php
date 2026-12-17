<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;

// Maintainer decision of 2026-11-13 on #2017: an install without a container engine keeps reviewing in its own process, and only one with an engine reviews in a job.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ContainerEngine::class)]
#[CoversClass(JobReview::class)]
#[CoversClass(JobReviews::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeTarget::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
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

    public function testAJobReviewOfARoundReadFromARepositoryRunsItsProbesAtTheRoundsHeadWithItsBaseAsTheHarness(): void
    {
        $asked = [];
        $authors = self::createStub(AuthorTrust::class);
        $authors->method('isAuthorTrusted')->willReturnCallback(static function (ChangeId $change, CommitId $head) use (&$asked): bool {
            $asked[] = [$change, $head];

            return true;
        });
        $fixture = new RoundFixture(
            self::getContainer(),
            engine: new ContainerEngine('docker'),
            authors: $authors,
        );
        $source = new ChangeSource('/repos/alpha', 'main');
        $fixture->startFromSource($source);
        $vendor = new VerdictPerRole();

        $fixture->deliver($fixture->bus->messages[0], $vendor);

        $round = $fixture->reviewer($fixture->bus->messages[0]->reviewerId)->round();
        $commits = $round->identity()->commits;
        self::assertEquals([[new ChangeId($round->change()), $commits->head]], $asked);
        $target = $vendor->jobs[0]?->probes->target;
        self::assertInstanceOf(ProbeTarget::class, $target);
        self::assertEquals($source, $target->at->source);
        self::assertEquals([$commits->head, $commits->base], [$target->at->commit, $target->harness]);
    }

    // The boot gate skips such a head, so no probe or canary may run its code either.
    public function testAJobReviewOfAnUntrustedOrUncheckedAuthorsHeadGetsProbesThatAreRefused(): void
    {
        $denied = self::createStub(AuthorTrust::class);
        $denied->method('isAuthorTrusted')->willReturn(false);
        $unanswered = self::createStub(AuthorTrust::class);
        $unanswered->method('isAuthorTrusted')->willThrowException(new RuntimeException('the forge is down'));
        // GitHub's, as production wires it, because it vouches for no local branch (intakt:review, intakt:demo, start_review).
        $github = self::getContainer()->get('intakt.test.author_trust');
        self::assertInstanceOf(AuthorTrust::class, $github);

        foreach ([$denied, $unanswered, $github] as $authors) {
            $fixture = new RoundFixture(
                self::getContainer(),
                engine: new ContainerEngine('docker'),
                authors: $authors,
            );
            $fixture->startFromSource(new ChangeSource('/repos/alpha', 'main'));
            $vendor = new VerdictPerRole();

            $fixture->deliver($fixture->bus->messages[0], $vendor);

            $job = $vendor->jobs[0] ?? null;
            self::assertInstanceOf(JobReview::class, $job);
            self::assertNull($job->probes->target);
        }
    }

    public function testAJobReviewOfARoundWithoutARecordedRepositoryGetsProbesThatAreRefused(): void
    {
        $vendor = $this->reviewedOn(new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker')));

        self::assertNull($vendor->jobs[0]?->probes->target);
    }

    public function testEachReviewerOfARoundSpendsABudgetOfItsOwn(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));
        $fixture->start(2);
        $vendor = new VerdictPerRole();

        $fixture->deliver($fixture->bus->messages[0], $vendor);
        $fixture->deliver($fixture->bus->messages[1], $vendor);

        self::assertCount(2, $vendor->jobs);
        self::assertNotSame($vendor->jobs[0]?->probes, $vendor->jobs[1]?->probes);
    }

    // By the reviewer's id, never its role, because a rule may add a second reviewer of a role the panel has.
    public function testEachReviewerKeepsItsBudgetUnderItsOwnId(): void
    {
        $fixture = new RoundFixture(self::getContainer(), engine: new ContainerEngine('docker'));
        $fixture->start(2);
        $vendor = new VerdictPerRole();

        $fixture->deliver($fixture->bus->messages[0], $vendor);
        $fixture->deliver($fixture->bus->messages[1], $vendor);

        self::assertSame([$fixture->bus->messages[0]->reviewerId, $fixture->bus->messages[1]->reviewerId], [$vendor->jobs[0]?->probes->review, $vendor->jobs[1]?->probes->review]);
    }

    public function testARetryOfAJobReviewWithLessTimeSpendsWhatIsLeftOfTheSameBudget(): void
    {
        $job = new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', self::createStub(JobReviewer::class));

        self::assertSame($job->probes, $job->within(60)->probes);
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

    private function reviewedOn(RoundFixture $fixture): VerdictPerRole
    {
        $fixture->start(1);
        $vendor = new VerdictPerRole();
        $fixture->deliver($fixture->bus->messages[0], $vendor);

        return $vendor;
    }
}
