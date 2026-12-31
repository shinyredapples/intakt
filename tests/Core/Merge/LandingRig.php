<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\BranchCleanup\Infrastructure\CleanupPolicies;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingOrder;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlotsHandler;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLandingHandler;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedBranch;
use Intakt\Core\Merge\UseCase\FinishLanding\LandedTask;
use Intakt\Core\Merge\UseCase\FinishLanding\LandingUnfinished;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\DependencyDecisionOpen;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\LastMergeOfMain;
use Intakt\Core\Merge\UseCase\Land\MainPush;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Core\Merge\UseCase\Land\NewerJudgment;
use Intakt\Core\Merge\UseCase\Land\SentBackWork;
use Intakt\Core\Merge\UseCase\Land\TurnEnd;
use Intakt\Core\Merge\UseCase\Land\TurnPush;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\HeadJudgments;
use Intakt\Core\Review\Contract\LandingCatchUps;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\OwnerAnswers;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

// Real database and ledger, so tests see rows and lines; captured jobs and local locks let a test choose the worker order.
final class LandingRig implements MessageBusInterface
{
    public const string FIRST = '1111111111111111111111111111111111111111';
    public const string SECOND = '2222222222222222222222222222222222222222';
    public const string THIRD = '3333333333333333333333333333333333333333';

    /** @var list<Land> */
    public array $queued = [];

    /** @var list<MergeLeftUnlanded> */
    public array $unlanded = [];

    /** @var list<FinishLanding> */
    public array $finishing = [];

    // A project whose jobs the queue refuses, so a test can fail the enqueue after the ledger appended the promotion.
    public ?string $refusingJobsOf = null;

    // Off by default, because a project that sets no clean_other_branches lets Intakt touch only its own branches.
    public bool $cleansOtherBranches = false;

    // Set by a test that fails the finishing job's own statements, because every other test runs them on the real connection.
    public ?FailingAttemptConnection $failing = null;

    // Null takes the application's, because only a test of a refused or unreadable catch-up needs one of its own.
    public ?LandingCatchUps $catchUps = null;

    // Null reads them from the landing's world, because only a test on a migrated install follows them through the application's own forge adapter.
    public ?OwnerAnswers $ownerAnswers = null;

    public readonly MockClock $clock;

    public readonly LockFactory $lockFactory;

    public readonly Ledger $ledger;

    public readonly LandingWorld $world;

    private readonly Connection $connection;

    /** @var list<object> */
    public array $dispatched = [];

    // Prepared when the test set up the database itself, because emptying it here would drop the kept tables of the migrations.
    public function __construct(private readonly TestContainer $container, bool $prepared = false)
    {
        // Rows only, because rebuilding every table for each landing test took more than a third of these tests' time on SQLite.
        if (!$prepared) {
            EmptyDatabase::rowsIn($container);
        }
        $this->connection = $container->get(EntityManagerInterface::class)->getConnection();
        $this->ledger = $container->get(Ledger::class);
        $this->clock = new MockClock('2026-12-19 10:00:00', 'UTC');
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->world = new LandingWorld();
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($message instanceof Land && $message->project === $this->refusingJobsOf) {
            throw new TransportException('the queue refused the job');
        }

        if ($message instanceof Land) {
            $this->queued[] = $message;
        }

        if ($message instanceof FinishLanding) {
            $this->finishing[] = $message;
        }

        if ($message instanceof MergeLeftUnlanded) {
            $this->unlanded[] = $message;
        }

        $this->dispatched[] = $message;

        return new Envelope($message);
    }

    // For a test that writes rows as another release of Intakt would.
    public function connection(): Connection
    {
        return $this->connection;
    }

    public function slots(): LandingSlots
    {
        return new LandingSlots($this->connection);
    }

    public function turns(?Ledger $ledger = null): LandingTurns
    {
        return new LandingTurns($this->slots(), $this->order(), $ledger ?? $this->ledger, $this, $this->clock, new LandingJobLocks($this->lockFactory));
    }

    public function order(): LandingOrder
    {
        return LedgerLandingOrder::over($this->ledger);
    }

    // Through the review lane's own writer, because landing must read exactly the line that lane records.
    public function markBlocker(string $project, string $change, string $head): void
    {
        new LedgerMarkedBlockers($this->ledger, new NullLogger())->record(new MarkedBlocker($project, 12, $change, $head, $this->clock->now()));
    }

    public function queue(): HandReadyHead
    {
        return new HandReadyHead($this->slots(), $this->turns(), $this->clock);
    }

    public function land(?StartGuard $guard = null): LandHandler
    {
        return $this->landOn($this->connection, $this->turns(), $guard);
    }

    // On a connection of the test's choice, because two workers of one database only meet on connections of their own.
    public function landOn(Connection $connection, LandingTurns $turns, ?StartGuard $guard = null): LandHandler
    {
        $slots = new LandingSlots($connection);
        $attempts = new LandingAttempts($connection);
        $locks = new LandingJobLocks($this->lockFactory);
        $ends = new TurnEnd($slots, $turns);
        $mainPush = new MainPush($this->world, $attempts, new AttemptRecords($attempts, $slots, $turns, $this->catchUps(), $this, $this->clock), $slots, new TurnPush($slots, $locks), $ends, $this->newerJudgment($slots));
        $lastMerge = new LastMergeOfMain($this->readiness(), $this->world, $this->world, $slots, $turns);

        return new LandHandler($slots, $locks, $this->clock, $guard ?? $this->world, $lastMerge, $this->mergedHead($slots), $mainPush, $ends);
    }

    public function mergedHead(LandingSlots $slots, ?LockFactory $locks = null): MergedHead
    {
        return new MergedHead($this->readiness(), $this->world, $this->world, $this->world, $slots, new TurnPush($slots, new LandingJobLocks($locks ?? $this->lockFactory)));
    }

    public function attempts(): LandingAttempts
    {
        return new LandingAttempts($this->connection);
    }

    public function records(?Ledger $ledger = null): AttemptRecords
    {
        return new AttemptRecords($this->attempts(), $this->slots(), $this->turns($ledger), $this->catchUps(), $this, $this->clock);
    }

    public function failingAttempts(): FailingAttemptConnection
    {
        return $this->failing = DriverManager::getConnection(['wrapperClass' => FailingAttemptConnection::class] + $this->connection->getParams(), $this->connection->getConfiguration());
    }

    public function finish(LandedForge $forge, ?Ledger $ledger = null): FinishLandingHandler
    {
        $attempts = new LandingAttempts($this->failing ?? $this->connection);

        return new FinishLandingHandler(
            new LandingJobLocks($this->lockFactory),
            $attempts,
            $this->records($ledger),
            $this->slots(),
            $this->world,
            new LandedTask($this->world, $this->world, $forge),
            new LandedBranch($this->world, $forge, $forge, [$forge], new CleanupPolicies(['alpha' => ['clean_other_branches' => $this->cleansOtherBranches, 'keep_branches' => []]]), $attempts, $this->clock),
            $this->clock,
        );
    }

    // What the job came back with, so a test decides when the next delivery runs.
    public function deliverFinish(FinishLanding $job, LandedForge $forge, ?Ledger $ledger = null): ?LandingUnfinished
    {
        try {
            $this->finish($forge, $ledger)($job);
        } catch (LandingUnfinished $unfinished) {
            return $unfinished;
        }

        return null;
    }

    // One delivery as Messenger makes it; a held job is answered instead of thrown, so a test decides when it comes back.
    public function deliver(Land $job, ?StartGuard $guard = null): ?LandingHeld
    {
        try {
            $this->land($guard)($job);
        } catch (LandingHeld $held) {
            return $held;
        }

        return null;
    }

    public function readiness(): LandingReadiness
    {
        return new LandingReadiness($this->world, $this->world, $this->world, $this->slots(), new SentBackWork($this->ledger, new WatchedHeads($this->ledger)), $this->newerJudgment($this->slots()), new DependencyDecisionOpen(new HandedOverChanges($this->ledger), new WatchedHeads($this->ledger), $this->ownerAnswers ?? $this->answersOfTheWorld()));
    }

    // Real git on the bare remote in place of the scripted answers, for a test that must see where main ended up.
    public function landOnTheRemoteOf(MergeScenario $scenario): void
    {
        $this->world->pullBranch = 'intakt/task';
        $this->world->mainTip = static fn (): string => $scenario->tipOf('main');
        $this->world->preparing = static fn (BranchMerge $merge): PreparedMerge|MainConflicts => $scenario->merges()->prepare($merge, $scenario->remote);
        $this->world->publishing = static fn (PreparedMerge $merge) => $scenario->merges()->publish($merge, $scenario->remote);
        $this->world->movingMain = static fn (BranchMerge $landing): MainStanding => $scenario->advances()->advance($landing, $scenario->remote);
    }

    public function newerJudgment(LandingSlots $slots): NewerJudgment
    {
        return new NewerJudgment($this->container->get(HeadJudgments::class), $slots);
    }

    public function check(?Ledger $ledger = null, LoggerInterface $logger = new NullLogger(), ?LockFactory $locks = null): CheckLandingSlotsHandler
    {
        return new CheckLandingSlotsHandler($this->slots(), $this->turns($ledger), new LandingJobLocks($locks ?? $this->lockFactory), $this->clock, $logger);
    }

    public function boards(): StoredLandingBoards
    {
        return new StoredLandingBoards($this->slots(), $this->order());
    }

    // Otherwise the re-read sees a moved head, because the checks were confirmed on the handed one.
    public function hand(string $project, string $change, string $head): void
    {
        $this->world->pullHeads[$change] = $head;
        $this->queue()->handReadyHead($project, new ChangeId($change), new CommitId($head));
    }

    // A hand-off dispatches another job. Drain those jobs too so the test observes the whole queue.
    public function runQueuedJobs(): void
    {
        while ([] !== $this->queued) {
            $job = array_shift($this->queued);
            $this->land()($job);
        }
    }

    public function holderOf(string $project): ?string
    {
        return $this->slots()->holderOf($project)?->change;
    }

    /**
     * @return list<string>
     */
    public function waitingIn(string $project): array
    {
        return array_map(static fn (ReadyHead $ready): string => $ready->change, $this->slots()->waiting($project));
    }

    // In append order, so tests verify the full slot history.
    /**
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::LandingSlotTaken, LedgerEventKind::LandingHandedOff, LedgerEventKind::LandingRefused, LedgerEventKind::LandingMergePrepared, LedgerEventKind::LandingAttempted, LedgerEventKind::HeadLanded, LedgerEventKind::LandingSlotReleased) as $recorded) {
            $lines[] = $this->lineOf($recorded);
        }

        return $lines;
    }

    private function answersOfTheWorld(): OwnerAnswers
    {
        return new OwnerApprovedHeads(new WatchedHeads($this->ledger), $this->world, new ChangePublications($this->lockFactory), new WatcherLedger($this->ledger), $this->container->get(Redactor::class), new OwnerDecisionReads(new ArrayAdapter(), $this->clock));
    }

    private function catchUps(): LandingCatchUps
    {
        return $this->catchUps ?? $this->container->get(LandingCatchUps::class);
    }

    private function lineOf(RecordedEvent $recorded): string
    {
        $fields = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($fields));

        return $recorded->event->kind->value.' '.implode(' ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_diff_key($fields, ['head' => true, 'merged' => true, 'main' => true, 'identity' => true, 'turn' => true])));
    }
}
