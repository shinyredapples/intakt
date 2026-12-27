<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxy;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewProxyWait;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// On an engine that holds only an image of an earlier release, because an updated install finds that and each reviewer's job would fail on it.
#[Group('persistence')]
#[CoversClass(RunReviewRoundHandler::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewProxyWait::class)]
#[CoversClass(ReviewerPanels::class)]
#[UsesClass(ReviewProxyCheck::class)]
#[UsesClass(ReviewProxyUnavailable::class)]
#[UsesClass(PrepareReviewProxy::class)]
#[UsesClass(StartGateWait::class)]
final class ReviewProxyAdmissionTest extends KernelTestCase
{
    private MismatchedReviewProxy $proxy;
    private RoundFixture $fixture;

    public function testNoRoundOpensAndNoReviewerIsQueuedOnAnImageOfAnEarlierRelease(): void
    {
        $refusal = $this->refusalOfAStart();

        self::assertStringContainsString('docker build -t '.MismatchedReviewProxy::releaseImage().' docker/egress-proxy', $refusal);
        self::assertSame([[], [], []], [$this->fixture->storedRounds(), $this->fixture->ledgerKinds(), $this->fixture->bus->messages]);
    }

    public function testARoundStaysRefusedWhileTheBuildFailsAndOpensOnceTheImageIsThere(): void
    {
        $this->proxy->engine->images->failBuildsWith('no route to host');
        $this->refusalOfAStart();
        $this->proxy->runTheQueuedBuild();
        $this->refusalOfAStart();
        self::assertSame([], $this->fixture->storedRounds());

        $this->proxy->engine->images->buildAgain();
        $this->proxy->runTheQueuedBuild();
        $this->fixture->start(1);

        self::assertCount(1, $this->fixture->storedRounds());
        self::assertCount(1, $this->fixture->bus->messages);
    }

    // The image changes after the round opened, because an update leaves reviewers in the queue that the release before admitted.
    public function testAReviewerQueuedBeforeTheUpdateWaitsWithoutAnAttemptAndReviewsOnceTheImageIsThere(): void
    {
        $this->proxy->engine->images->holdOnly(MismatchedReviewProxy::releaseImage());
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $this->proxy->engine->images->holdOnly('intakt-egress-proxy');
        $kinds = $this->fixture->ledgerKinds();
        $vendor = new VerdictPerRole();

        $this->fixture->deliver($this->fixture->bus->messages[0], $vendor);

        self::assertSame([0, ReviewerState::Queued, $kinds], [$vendor->calls, $this->stateOf($round), $this->fixture->ledgerKinds()]);
        self::assertSame([null, StartGateWait::START_WAIT_SECONDS * 1000], $this->fixture->bus->delays);
        self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);

        $this->proxy->runTheQueuedBuild();
        $this->fixture->deliver($this->fixture->bus->messages[1], $vendor);

        self::assertSame([1, ReviewerState::Verdict], [$vendor->calls, $this->stateOf($round)]);
    }

    // The worker stops between storing the last verdict and completing the round, so only the returned message can still complete it.
    public function testAReviewerThatFinishedBeforeItsWorkerStoppedCompletesTheRoundWithoutTheImage(): void
    {
        $this->proxy->engine->images->holdOnly(MismatchedReviewProxy::releaseImage());
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $message = $this->fixture->bus->messages[0];
        $reviewer = $this->fixture->takeAndStop($message);
        $verdict = PendingVerdict::of($reviewer, new VendorReview(new Verdict(Decision::Approve, [], [], [])));
        $answeredAStop = $this->fixture->leases(self::getContainer()->get(EntityManagerInterface::class))->recordVerdict($reviewer, $verdict);
        self::assertFalse($answeredAStop);
        self::assertSame([ReviewerState::Verdict, RoundState::Collecting], [$this->stateOf($round), $this->fixture->round($round)->state()]);
        $this->proxy->engine->images->holdOnly('intakt-egress-proxy');
        $vendor = new VerdictPerRole();

        $this->fixture->deliver($message, $vendor);

        self::assertSame([0, RoundState::Complete], [$vendor->calls, $this->fixture->round($round)->state()]);
        self::assertSame([[$message], []], [$this->fixture->bus->messages, $this->proxy->queued]);
    }

    protected function setUp(): void
    {
        $this->proxy = new MismatchedReviewProxy();
        $this->fixture = new RoundFixture(
            self::getContainer(),
            engine: new ContainerEngine('docker'),
            proxy: $this->proxy->check(),
        );
    }

    private function refusalOfAStart(): string
    {
        try {
            $this->fixture->start(1);
        } catch (ReviewProxyUnavailable $refusal) {
            return $refusal->getMessage();
        }

        self::fail('The round opened on an engine without the proxy image of this release.');
    }

    private function stateOf(string $round): ReviewerState
    {
        return $this->fixture->round($round)->reviewers()[0]->state();
    }
}
