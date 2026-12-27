<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(BudgetGuard::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(RunReviewRoundHandler::class)]
#[CoversClass(StartGateWait::class)]
#[CoversClass(RoundStarts::class)]
#[CoversClass(StartRefused::class)]
#[UsesClass(StartDecision::class)]
#[UsesClass(StartedRounds::class)]
final class OfflineStartOrderTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private RecordingCommandBus $watcherStarts;
    private RoundStarts $starts;

    public function testWhileOfflineANewReviewerAndANewWatcherLookAreRefusedAndOnceOnlineBothStartWithoutAnyClockAdvance(): void
    {
        $round = $this->fixture->start(1);
        $reviewer = $this->fixture->bus->messages[0];
        $vendor = new VerdictPerRole();
        $before = $this->fixture->clock->now();

        $this->fixture->network->offline = true;
        self::assertSame(StartDecision::Offline, $this->fixture->guard()->decideRound());
        $this->fixture->deliver($reviewer, $vendor);
        $this->watcherLooks();

        self::assertSame(0, $vendor->calls);
        self::assertSame(ReviewerState::Queued, $this->fixture->round($round->id()->toRfc4122())->reviewers()[0]->state());
        self::assertSame([], $this->watcherStarts->started);

        $this->fixture->network->offline = false;
        self::assertSame(StartDecision::Start, $this->fixture->guard()->decideRound());
        $this->fixture->deliver($reviewer, $vendor);
        $this->watcherLooks();

        self::assertSame(1, $vendor->calls);
        self::assertSame(ReviewerState::Verdict, $this->fixture->round($round->id()->toRfc4122())->reviewers()[0]->state());
        self::assertCount(1, $this->watcherStarts->started);
        self::assertEquals($before, $this->fixture->clock->now());
    }

    public function testAReviewerRefusedOfflineIsQueuedAgainWithTheFixedWaitAndNoFailure(): void
    {
        $round = $this->fixture->start(1);
        $this->fixture->network->offline = true;

        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole());

        self::assertSame([null, StartGateWait::START_WAIT_SECONDS * 1000], $this->fixture->bus->delays);
        self::assertSame($this->fixture->bus->messages[0], $this->fixture->bus->messages[1]);
        $stored = $this->fixture->round($round->id()->toRfc4122())->reviewers()[0];
        self::assertNull($stored->failure());
        self::assertFalse($stored->hasRestarted());
    }

    public function testAReviewerAlreadyRunningKeepsRunningToItsVerdictWhenTheNetworkGoesOffline(): void
    {
        $round = $this->fixture->start(1);
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturnCallback(function (): VendorReview {
            $this->fixture->network->offline = true;

            return new VendorReview(new Verdict(Decision::Approve, [], [], []));
        });

        $this->fixture->deliver($this->fixture->bus->messages[0], $vendor);

        self::assertSame(ReviewerState::Verdict, $this->fixture->round($round->id()->toRfc4122())->reviewers()[0]->state());
    }

    public function testANewReviewRoundIsRefusedWithTheCauseOfflineAndNothingIsStored(): void
    {
        $this->fixture->network->offline = true;

        try {
            $this->fixture->start(1);
            self::fail('The round opened while offline.');
        } catch (StartRefused $refused) {
            self::assertSame(StartDecision::Offline, $refused->decision);
        }

        self::assertSame([], $this->fixture->storedRounds());
        self::assertSame([], $this->fixture->bus->dispatched);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->watcherStarts = new RecordingCommandBus();
        $entities = $this->fixture->entities;
        $rounds = new StartedRounds($entities, new PendingHeads($entities, $this->fixture->clock), new DiscardedRounds($this->watcherStarts, new NullLogger()));
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());
        // The lane admits the head every time, because this test is about the start gate's order and not about admission.
        $lane = self::createStub(ReviewLaneAdmission::class);
        $lane->method('takeAdmitted')->willReturn(true);
        $lane->method('startWithCyclesLeft')->willReturnCallback(static fn (AdmittedReviewHead $admitted, Closure $start): mixed => $start());
        $this->starts = new RoundStarts($this->watcherStarts, $rounds, new WatcherLedger(new InMemoryLedger()), $labels, $this->fixture->guard(), $lane, self::createStub(ReviewLaneQueue::class), new ClosedPullRequestStop(self::createStub(PullRequestStates::class), new NullLogger()), new ReviewSlots($entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()), new ReadyReviewProxy());
    }

    private function watcherLooks(): void
    {
        $green = new HeadDecision(RecordedForge::change('7', 'b', '2026-10-30T11:00:00Z'), HeadAdmission::Green);
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', new RecordedTitle(), new TrustedAuthors());
        $this->starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, $green, $project->taskAt($green->change));
    }
}
