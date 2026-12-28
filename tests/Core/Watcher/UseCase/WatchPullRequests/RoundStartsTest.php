<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedTask;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(RoundStarts::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(ReviewProxyUnavailable::class)]
#[UsesClass(ClosedPullRequestStop::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(WatchedTask::class)]
final class RoundStartsTest extends KernelTestCase
{
    private ?BranchChangeState $state = null;
    private BufferingLogger $log;

    /** @var list<bool> */
    private array $readInTransaction = [];

    private ?ReviewProxy $proxy = null;

    /** @var list<bool> */
    private array $proxyAskedInTransaction = [];

    public function testAHeadThatAlreadyHasItsRoundSettlesWithoutReadingTheTitleAgain(): void
    {
        $reads = 0;
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback(static function () use (&$reads): ChangeText {
            return 1 === ++$reads ? new ChangeText('fix: keep the watched title in the task', '') : throw new ForgeReadFailed('The title is unavailable.');
        });
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());
        $decision = new HeadDecision($open, HeadAdmission::Green);

        $admitted = $starts->admittedAs(self::createStub(AdmittedReviewHead::class));
        $admitted->startFor($project, $decision, $project->taskAt($open));
        $admitted->startFor($project, $decision, $project->taskAt($open));

        self::assertSame(1, $reads);
        self::assertCount(1, $bus->started);
    }

    public function testAHeadTheLaneHasNotAdmittedStartsNoRoundAndReadsNoTitle(): void
    {
        $reads = 0;
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback(static function () use (&$reads): ChangeText {
            ++$reads;

            return new ChangeText('fix: keep the watched title in the task', '');
        });
        $bus = new RecordingCommandBus();
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());

        $this->roundStarts($bus)->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertSame(0, $reads);
        self::assertSame([], $bus->started);
    }

    // The start found the pull request merged since the listing, so the tick ends quietly with nothing stored, and the head is asked about again only while a listing still names it.
    public function testAStartThatStopsForAClosedPullRequestStoresNoRoundAndFailsNoHead(): void
    {
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturn(new ChangeText('fix: keep the watched title in the task', ''));
        $bus = new RecordingCommandBus();
        $bus->whileStarting = static fn (StartReviewAtHead $start): never => throw PullRequestClosed::before(new ChangeId($start->start->round->change), BranchChangeState::Merged);
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());
        $rounds = self::getContainer()->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);

        $starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertCount(1, $bus->started);
        self::assertFalse($rounds->hasStartedAt('alpha', $open));
    }

    public function testAPullRequestMergedBeforeItsStartQueuesNoStartAndLogsWhy(): void
    {
        $this->state = BranchChangeState::Merged;
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = $this->project();
        $rounds = self::getContainer()->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);

        $starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertSame([], $bus->started);
        self::assertFalse($rounds->hasStartedAt('alpha', $open));
        self::assertSame([['info', 'The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.', ['change' => '7', 'project' => 'alpha', 'state' => 'merged', 'head' => $open->head->hash]]], $this->log->cleanLogs());
    }

    // On SQLite the start transaction holds the write lock, so a forge read inside it would keep every other writer waiting for as long as GitHub takes.
    public function testThePullRequestIsReadOpenBeforeTheStartTransactionAndTheStartIsNotAskedToReadItAgain(): void
    {
        $this->state = BranchChangeState::Open;
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = $this->project();

        $starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertSame([false], $this->readInTransaction);
        self::assertCount(1, $bus->started);
        self::assertTrue($bus->started[0]->readOpen);
    }

    public function testAChangeThatNamesNoPullRequestLeavesTheStateReadToTheStart(): void
    {
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = $this->project();

        $starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertCount(1, $bus->started);
        self::assertFalse($bus->started[0]->readOpen);
    }

    public function testAHeadWaitsUnreadWhileTheProxyImageIsMissingAndStartsOnceItIsThere(): void
    {
        $this->proxy = $this->proxyMissingWhenFirstAsked();
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus)->admittedAs(self::createStub(AdmittedReviewHead::class));
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = $this->project();
        $decision = new HeadDecision($open, HeadAdmission::Green);
        $rounds = self::getContainer()->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);

        $starts->startFor($project, $decision, $project->taskAt($open));

        self::assertSame([[], [], false], [$bus->started, $this->readInTransaction, $rounds->hasStartedAt('alpha', $open)]);

        $starts->startFor($project, $decision, $project->taskAt($open));
        $starts->startFor($project, $decision, $project->taskAt($open));

        self::assertCount(1, $bus->started);
        self::assertSame([false, false], $this->proxyAskedInTransaction);
    }

    // Only the round knows its panel, so its refusal is a wait too and no failure of the head, and the build it queued is rolled back with it.
    public function testARoundRefusedForItsPanelStoresNothingAndQueuesTheBuildAfterTheRollback(): void
    {
        $queuedInTransaction = [];
        $this->proxy = self::createStub(ReviewProxy::class);
        $this->proxy->method('queueBuildAfter')->willReturnCallback(static function () use (&$queuedInTransaction): void {
            $queuedInTransaction[] = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->isTransactionActive();
        });
        $bus = new RecordingCommandBus();
        $bus->whileStarting = static fn (): never => throw ReviewProxyUnavailable::imageMissing('intakt-egress-proxy:sample');
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = $this->project();
        $rounds = self::getContainer()->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);

        $starts->admittedAs(self::createStub(AdmittedReviewHead::class))->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertCount(1, $bus->started);
        self::assertFalse($rounds->hasStartedAt('alpha', $open));
        self::assertSame([false], $queuedInTransaction);
    }

    protected function setUp(): void
    {
        $this->log = new BufferingLogger();
    }

    private function project(): WatchedProject
    {
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturn(new ChangeText('fix: keep the watched title in the task', ''));

        return new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());
    }

    private function roundStarts(RecordingCommandBus $bus): RoundStarts
    {
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $rounds = $container->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);
        $guard = self::createStub(StartGuard::class);
        $guard->method('decideRound')->willReturn(StartDecision::Start);
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());

        $lane = self::createStub(ReviewLaneAdmission::class);
        $lane->method('takeAdmitted')->willReturn(true);
        $lane->method('startWithCyclesLeft')->willReturnCallback(static fn (AdmittedReviewHead $admitted, Closure $start): mixed => $start());

        $entities = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $pullRequests = self::createStub(PullRequestStates::class);
        $pullRequests->method('stateOf')->willReturnCallback(function () use ($entities): ?BranchChangeState {
            $this->readInTransaction[] = $entities->getConnection()->isTransactionActive();

            return $this->state;
        });

        return new RoundStarts($bus, $rounds, new WatcherLedger(new InMemoryLedger()), $labels, $guard, $lane, self::createStub(ReviewLaneQueue::class), new ClosedPullRequestStop($pullRequests, $this->log), new ReviewSlots($entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()), $this->proxy ?? new ReadyReviewProxy());
    }

    // Notes whether it was asked inside the start's transaction, because a rollback there would take the queued build of the image with it.
    private function proxyMissingWhenFirstAsked(): ReviewProxy
    {
        $proxy = self::createStub(ReviewProxy::class);
        $proxy->method('requireReadyForEveryPanelOf')->willReturnCallback(function (): void {
            $this->proxyAskedInTransaction[] = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->isTransactionActive();

            if (1 === count($this->proxyAskedInTransaction)) {
                throw ReviewProxyUnavailable::imageMissing('intakt-egress-proxy:sample');
            }
        });

        return $proxy;
    }
}
