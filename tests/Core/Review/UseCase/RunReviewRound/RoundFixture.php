<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Memory\Contract\MemoryIndex;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Core\Review\Contract\RoundVerdicts;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Core\Review\Domain\ChangeFindings;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\AddedLinesInCheckout;
use Intakt\Core\Review\Infrastructure\ChangeText;
use Intakt\Core\Review\Infrastructure\DiffAddedLines;
use Intakt\Core\Review\Infrastructure\DiffHunks;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\EscalationAgent;
use Intakt\Core\Review\Infrastructure\EscalationPrompt;
use Intakt\Core\Review\Infrastructure\FindingKeys;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\Infrastructure\SettledCode;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\Infrastructure\StoredRoundStalls;
use Intakt\Core\Review\Infrastructure\UntouchedFileQuotes;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\DecideRound\KeptDecisions;
use Intakt\Core\Review\UseCase\DecideRound\PublishDecidedRound;
use Intakt\Core\Review\UseCase\DecideRound\RecordFailedVerdictStepHandler;
use Intakt\Core\Review\UseCase\DecideRound\RecordRecurringP1s;
use Intakt\Core\Review\UseCase\DecideRound\RecurringP1s;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\BudgetHandOvers;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalatedHeads;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalateRecurringP1Handler;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationRequests;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\HolderReReviews;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\StandingHandOvers;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLandingHandler;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\LandingExclusions;
use Intakt\Core\Review\UseCase\IndexResolvedFindings\IndexResolvedFindings;
use Intakt\Core\Review\UseCase\IndexResolvedFindings\IndexResolvedFindingsHandler;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\HeadsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\PushesBeforeTheOwner;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReadVerdicts\VerdictsOfRoundHandler;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Review\UseCase\RunReviewRound\BlockReviewerOfFailedMessage;
use Intakt\Core\Review\UseCase\RunReviewRound\CertainRejection;
use Intakt\Core\Review\UseCase\RunReviewRound\EndedReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\EndedRoundCheckouts;
use Intakt\Core\Review\UseCase\RunReviewRound\HeadCheckOfRound;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\KeptReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\LiveRoundProgress;
use Intakt\Core\Review\UseCase\RunReviewRound\ProtectedParts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReplacedHeadReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewedHeads;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerVerdicts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewProxyWait;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundOpening;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ScopedReReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\SettledHeads;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Core\Review\UseCase\RunReviewRound\SubstituteTurns;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\CiOfAskedHeads;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\Infrastructure\StoredOwedReads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Vendor\Contract\EscalationReviews;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\GuardOverTheNetwork;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Merge\LedgerLandingOrder;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1\QueuedEscalations;
use Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1\StartedReviews;
use Intakt\Tests\Core\Review\UseCase\SettleRejectedFindings\QueuedSettlements;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FlippableOutageStatus;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\WorkflowInterface;

// A round on the application's workflows and a SQLite database, with a bus that keeps the messages instead of queueing them, so a test delivers them in the order it chooses.
final readonly class RoundFixture
{
    public const string TASK = 'Add the thing.';
    public const string DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1,9 +1,9 @@\n-old\n+new\n";
    // Also changes RecordingBus.php, a file of the checkout, so an escalation of a finding that names it has the finding's hunk to show.
    public const string DIFF_OF_RECORDING_BUS = self::DIFF."diff --git a/RecordingBus.php b/RecordingBus.php\n@@ -3 +3 @@\n-old\n+new\n";
    public const string CHANGE = 'feat/thing';
    public const string MODEL = 'standard-model';
    public const string SUBSTITUTE_MODEL = 'substitute-model';

    public EntityManagerInterface $entities;
    public RecordingBus $bus;
    public QueuedEscalations $escalations;
    public QueuedSettlements $settlements;
    public DiscardedCheckouts $discards;
    public StartedReviews $reviewStarts;
    public MockClock $clock;
    public BufferingLogger $log;
    public EventDispatcher $events;
    public RecordedRoundUpdates $updates;
    public FlippableOutageStatus $network;
    // Shared by every guard the fixture builds, so a hold a test places reaches each worker's start gate.
    public HoldsInMemory $holds;
    // Open unless a test closes it, so a deploy's mark reaches every round start the fixture builds.
    public DeployAdmission $deployAdmission;
    private LockFactory $locks;
    private Ledger $ledger;
    private SerializerInterface $serializer;

    public function __construct(
        private TestContainer $container,
        private ProjectModes $modes = new ConfiguredProjectModes([]),
        private string $checkoutRoot = __DIR__,
        // None by default, as on the docker compose demo, so a review runs in the app's own process.
        private ContainerEngine $engine = new ContainerEngine(null),
        // The application's unless a test hands in one on a scripted job runner, because the build sandbox has no container engine.
        private ?JobReviewer $jobReviewer = null,
        public ScriptedConnectivity $connectivity = new ScriptedConnectivity(),
        // The flippable network unless a test hands in the probed status over the same connectivity, so a start then waits for the same check the resume poll asks.
        private ?OutageStatus $startGate = null,
        private AuthorTrust $authors = new TrustedAuthors(),
        // The watcher's own record unless a test hands in a proof it scripts.
        private ?ReplacedHeads $replacedHeads = null,
        // Not the application's check, because the fixture's reviews run on an engine that no test here starts.
        private ReviewProxy $proxy = new ReadyReviewProxy(),
        // The application's list over its mirrors unless a test names the protected paths itself.
        private ?ProtectedHeads $protected = null,
    ) {
        $entities = $container->get('doctrine.orm.entity_manager');
        $this->entities = $entities;
        $this->serializer = $container->get('serializer.stored');
        $this->bus = new RecordingBus();
        $this->escalations = new QueuedEscalations();
        $this->settlements = new QueuedSettlements();
        $this->discards = new DiscardedCheckouts();
        $this->deployAdmission = new DeployAdmission();
        $this->reviewStarts = new StartedReviews();
        $this->reviewStarts->taken = fn (string $change, int $number): bool => 0 < (int) $this->entities->createQuery(sprintf('SELECT COUNT(r) FROM %s r WHERE r.change.change = :change AND r.change.number = :number', ReviewRound::class))->setParameter('change', $change)->setParameter('number', $number)->getSingleScalarResult();
        $this->clock = new MockClock('2026-10-30 12:00:00', 'UTC');
        $this->log = new BufferingLogger();
        $this->events = new EventDispatcher();
        $this->updates = new RecordedRoundUpdates();
        $this->network = new FlippableOutageStatus();
        $this->holds = new HoldsInMemory($this->clock);
        $this->locks = new LockFactory(new InMemoryStore());
        $registry = $container->get('doctrine');
        $this->ledger = new DoctrineLedger($registry, $this->clock);
        $this->events->addListener(RoundDecided::class, new PublishDecidedRound($this->liveProgress($this->entities)));

        EmptyDatabase::rowsIn($container);
    }

    public function start(int $reviewers): ReviewRound
    {
        return $this->round($this->startOn($this->bus, $reviewers));
    }

    // As start(), on the sample project, because only the demo's reviewers end at once when their provider is limited.
    public function startOnTheSampleProject(int $reviewers): ReviewRound
    {
        $command = $this->commandFor(self::CHANGE, $reviewers);
        $target = new ReviewTarget(new ReviewSubject(SampleChange::PROJECT, $this->checkoutRoot, self::TASK, self::DIFF), $command->target->identity);

        return $this->round($this->startWith(new RunReviewRound($target, $command->panel, $command->round), $this->bus));
    }

    // On a panel the test hands in, so a round can run the reviewers a real configuration names.
    public function startOnPanel(Panel $panel, string $change = self::CHANGE): ReviewRound
    {
        $command = new RunReviewRound(new ReviewTarget($this->subject(), SampleIdentity::of(self::TASK, $panel)), $panel, new RequestedRound($change));

        return $this->round($this->startWith($command, $this->bus));
    }

    public function startOn(MessageBusInterface $queue, int $reviewers): string
    {
        return $this->startFor(self::CHANGE, $queue, $reviewers);
    }

    public function startFor(string $change, MessageBusInterface $queue, int $reviewers): string
    {
        return $this->startWith($this->commandFor($change, $reviewers), $queue);
    }

    // Two reviewers, as in startFor(), at the head the test names, so rounds of one change can review different commits.
    public function startAtHead(string $change, string $head): string
    {
        return $this->startWith($this->commandAt($change, $head, 2), $this->bus);
    }

    // As startAtHead(), with three reviewers under the quorum the test names, so two approvals can carry a round a third rejects.
    public function startAtHeadUnder(string $change, string $head, QuorumPolicy $quorum): string
    {
        $panel = new Panel($this->panelOf(3)->reviewers, $quorum);

        return $this->startWith(new RunReviewRound(new ReviewTarget($this->subject(), SampleIdentity::of(self::TASK, $panel, $head)), $panel, new RequestedRound($change)), $this->bus);
    }

    // As startAtHead(), on a diff the test writes, so a test can make the change longer than a prompt holds.
    public function startWithDiffAtHead(string $change, string $head, string $diff): string
    {
        $command = $this->commandAt($change, $head, 2);
        $target = new ReviewTarget(new ReviewSubject('alpha', $this->checkoutRoot, self::TASK, $diff), $command->target->identity);

        return $this->startWith(new RunReviewRound($target, $command->panel, $command->round), $this->bus);
    }

    // As startAtHead(), on a task and diff the test writes and onto the queue it hands in, so each head of a change can carry its own decisions and code.
    public function startSubjectAtHead(ReviewSubject $subject, string $head, MessageBusInterface $queue): string
    {
        $panel = $this->panelOf(2);

        return $this->startWith(new RunReviewRound(new ReviewTarget($subject, $this->identityFor($subject->task, $head)), $panel, new RequestedRound(self::CHANGE)), $queue);
    }

    // As startSubjectAtHead(), on the commits of a repository the test wrote, so a later round can be scoped to the delta between real heads.
    public function startSubjectOnCommits(ReviewSubject $subject, CommitRange $commits): string
    {
        $identity = new VerdictIdentity($commits, $this->identityFor($subject->task, $commits->head->hash)->terms);

        return $this->startWith(new RunReviewRound(new ReviewTarget($subject, $identity), $this->panelOf(2), new RequestedRound(self::CHANGE)), $this->bus);
    }

    public function identityFor(string $task, string $head): VerdictIdentity
    {
        return SampleIdentity::of($task, $this->panelOf(2), $head);
    }

    // As startAtHead(), read from a repository, so the ledger holds the source a next round of the change starts from.
    public function startFromRepositoryAtHead(string $change, string $head, Labels $labels = new Labels()): string
    {
        $command = $this->commandAt($change, $head, 2);
        $target = new ReviewTarget(new ReviewSubject('alpha', $this->checkoutRoot, self::TASK, self::DIFF_OF_RECORDING_BUS), $command->target->identity);

        return $this->startWith(new RunReviewRound($target, $command->panel, new RequestedRound($change, null, new ChangeSource('/repos/alpha', 'main'), $labels)), $this->bus);
    }

    // As startFromRepositoryAtHead(), so a re-review test can start from a round whose pull request text was left out.
    public function startWithPublishedTextLeftOutAtHead(string $change, string $head): string
    {
        $command = $this->commandAt($change, $head, 2);
        $target = new ReviewTarget(new ReviewSubject('alpha', $this->checkoutRoot, self::TASK, self::DIFF_OF_RECORDING_BUS), $command->target->identity);
        $requested = new RequestedRound($change, null, new ChangeSource('/repos/alpha', 'main'), publishedTextLeftOut: RequestedRound::UNCONFIRMED_TRUST);

        return $this->startWith(new RunReviewRound($target, $command->panel, $requested), $this->bus);
    }

    public function commandFor(string $change, int $reviewers): RunReviewRound
    {
        return $this->commandAt($change, SampleIdentity::HEAD, $reviewers);
    }

    public function startHandlerOn(MessageBusInterface $queue): RunReviewRoundHandler
    {
        return new RunReviewRoundHandler(new RoundOpening($this->rounds($this->entities), $this->roundLedger($this->ledger), $queue), $this->guard(), $this->proxy);
    }

    public function startFromSource(ChangeSource $source): string
    {
        return $this->startWith(new RunReviewRound(new ReviewTarget($this->subject(), $this->identityAt(SampleIdentity::HEAD, 1)), $this->panelOf(1), new RequestedRound(self::CHANGE, null, $source)), $this->bus);
    }

    // The identity names its own task and panel size, so a test can hand in one that does not describe the round.
    public function startWithIdentityOf(string $task, int $panelSize, int $reviewers): string
    {
        return $this->startWith(new RunReviewRound(new ReviewTarget($this->subject(), SampleIdentity::of($task, $this->panelOf($panelSize))), $this->panelOf($reviewers), new RequestedRound(self::CHANGE)), $this->bus);
    }

    public function identityAt(string $head, int $reviewers): VerdictIdentity
    {
        return SampleIdentity::of(self::TASK, $this->panelOf($reviewers), $head);
    }

    public function verdictsOf(VerdictsOfRound $query): RoundVerdicts
    {
        return new VerdictsOfRoundHandler($this->entities, new StoredVerdicts($this->serializer))($query);
    }

    /**
     * @return list<TrackedFinding>
     */
    public function storedFindings(string $change): array
    {
        $this->entities->clear();
        $stored = $this->entities->find(ChangeFindings::class, ['project' => 'alpha', 'change' => $change]);
        assert($stored instanceof ChangeFindings);

        return array_values($this->serializer->deserialize($stored->findingsJson(), TrackedFinding::class.'[]', JsonEncoder::FORMAT));
    }

    /**
     * @return list<Finding>
     */
    public function openFindingsOf(ReviewRound $round): array
    {
        return $this->rounds($this->entities)->openFindingsOf($round);
    }

    /**
     * @return list<ReviewRound>
     */
    public function storedRounds(): array
    {
        $this->entities->clear();

        return $this->entities->getRepository(ReviewRound::class)->findAll();
    }

    // A new handler on every delivery, as a restarted worker has, so nothing is carried in memory between two messages.
    public function deliver(ReviewWithReviewer $message, Vendor $vendor): void
    {
        $this->worker($this->entities, $vendor, $this->ledger)($message);
    }

    public function worker(EntityManagerInterface $entities, Vendor $vendor, Ledger $ledger): ReviewWithReviewerHandler
    {
        return new ReviewWithReviewerHandler($this->leases($entities, $ledger), $vendor, $this->rounds($entities, $ledger), new GoalpostRule(), $this->liveProgress($entities), $this->escalationsOfChangeOn($entities, $ledger), $this->connectivity, $this->guard(), new StartGateWait($this->leases($entities, $ledger), $this->bus), new ReviewProxyWait($this->proxy, new ReviewerPanels($entities), $this->bus), new JobReviews($this->engine, $this->jobReviewer ?? $this->container->get(JobReviewer::class), $ledger, $this->ledgerPayloads(), $this->authors), new HeadCheckOfRound($this->checkResults()), new ScopedReReviews($this->rounds($entities, $ledger), new StoredVerdicts($this->serializer), new RoundLedgerReading($ledger, $this->ledgerPayloads(), new ConfiguredPrices([])), new ProtectedParts(new HandedOverChanges($ledger), $this->protected ?? $this->container->get(ProtectedHeads::class), new PromptCut(new Fence()))), $this->reviewerVerdicts($entities, $ledger), new ReplacedHeadReviews($this->replacedHeads ?? $this->container->get(ReplacedHeads::class), new ReviewerPanels($entities), $this->leases($entities, $ledger), $this->liveProgress($entities), $this->checkoutsOn($entities), $this->log), $this->checkoutsOn($entities), $this->substituteTurns($entities, $ledger), $this->keptReviews($entities, $ledger), new EndedReviews($this->reviewerVerdicts($entities, $ledger), $this->leases($entities, $ledger)));
    }

    // The application's store, so a test records a head's check result where the check job records it.
    public function checkResults(): StoredCheckResults
    {
        return $this->container->get(StoredCheckResults::class);
    }

    // The fixture's one lock store, because the workers of one install share theirs and a worker on its own store would never find the publication taken.
    public function liveProgress(EntityManagerInterface $entities): LiveRoundProgress
    {
        return new LiveRoundProgress($this->rounds($entities), $this->updates, $this->locks, new StopRequests($this->ledger, $this->ledgerPayloads()), $this->noFailedJudgings());
    }

    // Over the injected start gate when a test gives one, else the fixture's network, so a test turns it offline between two steps; built anew each time, as each worker builds its own.
    public function guard(): StartGuard
    {
        return GuardOverTheNetwork::of($this->startGate ?? $this->network, $this->clock, $this->holds);
    }

    // A test that stops here has a worker killed right after it took the reviewer, because that is the row a kill leaves behind.
    public function takeAndStop(ReviewWithReviewer $message): RoundReviewer
    {
        return $this->leases($this->entities)->take($message->reviewerId);
    }

    // As a consumer of the Doctrine queue takes it, so the hold names the queue row a startup recovery may prove abandoned.
    public function takeAsDeliveryAndStop(ReviewWithReviewer $message, string $deliveryId): RoundReviewer
    {
        return $this->leases($this->entities)->take($message->reviewerId, $deliveryId);
    }

    public function judge(Vendor $vendor): DecideRoundHandler
    {
        return $this->judgeSettlingOn($vendor, $this->settlements);
    }

    // Settlements on the bus the test hands in, so a test can queue them on the application's Doctrine queue or make their send fail.
    public function judgeSettlingOn(Vendor $vendor, MessageBusInterface $settlements): DecideRoundHandler
    {
        $rejected = $this->rejectedFindingsOn($settlements);

        return new DecideRoundHandler(new DecidedRounds($this->rounds($this->entities), $this->storedFindingsOn($this->entities), $this->roundLedger($this->ledger), new ChangeText(new DiffPaths()), new DiffHunks(new DiffPaths()), new AddedLinesInCheckout(new DiffAddedLines(new DiffPaths()), $this->container->get(Redactor::class)), new DiffPaths(), new StoredVerdicts($this->serializer), $this->noFailedJudgings(), $this->recordRecurringP1s($this->ledger), $rejected, new RoundLedgerReading($this->ledger, $this->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision(), $this->reviewSlots(), $this->budgetHandOffs()), $vendor, $this->events, $this->container->get(Redactor::class), $rejected, new UntouchedFileQuotes(new DiffPaths()), $this->keptDecisions($this->ledger));
    }

    public function keptDecisions(Ledger $ledger): KeptDecisions
    {
        return new KeptDecisions($this->keptReviews($this->entities, $ledger), new StoredVerdicts($this->serializer), new RoundLedgerReading($ledger, $this->ledgerPayloads(), new ConfiguredPrices([])));
    }

    public function rejectedFindings(): RejectedFindings
    {
        return $this->rejectedFindingsOn($this->settlements);
    }

    public function rejectedFindingsOn(MessageBusInterface $settlements): RejectedFindings
    {
        return new RejectedFindings(new SettledCode(), $this->container->get(Redactor::class), $settlements);
    }

    public function recurringP1s(Ledger $ledger, InMemoryTransport $failed = new InMemoryTransport()): RecurringP1s
    {
        return new RecurringP1s($this->rounds($this->entities), $ledger, $this->ledgerPayloads(), new FailedVerdictSteps($failed, $ledger, $this->ledgerPayloads()));
    }

    public function recordRecurringP1s(Ledger $ledger, InMemoryTransport $failed = new InMemoryTransport()): RecordRecurringP1s
    {
        return new RecordRecurringP1s($this->recurringP1s($ledger, $failed), $this->keptVerdicts(), $this->roundLedger($ledger), $this->escalations, new RoundLedgerReading($ledger, $this->ledgerPayloads(), new ConfiguredPrices([])));
    }

    public function keptVerdicts(): KeptVerdicts
    {
        return new KeptVerdicts($this->entities, new MockClock('2026-11-21 10:00:00'));
    }

    // A new handler on every delivery, because a restarted worker has one too and a redelivery must find the kept verdict in the database, not in the handler; other locks stand for a key lock that expired.
    public function escalate(EscalateRecurringP1 $message, EscalationReviews $reviews, ?LockFactory $locks = null): void
    {
        $this->escalationHandler($reviews, $locks ?? $this->locks, $this->ledger)($message);
    }

    // Moved after storing, because only an older install stored a round under another spelling.
    public function moveToOldSpelling(string $change, string $oldSpelling): void
    {
        if ($this->entities->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            Assert::markTestSkipped('MySQL and MariaDB compare the address without letter case, so an old spelling that differs only in letter case shares the row of the canonical one there.');
        }

        foreach (['change_findings', 'review_round'] as $table) {
            $this->entities->getConnection()->executeStatement(sprintf('UPDATE %s SET change_ref = ? WHERE change_ref = ?', $table), [$oldSpelling, $change]);
        }

        $this->entities->clear();
    }

    // Another ledger for the hand-over reads alone, so a test can commit a hand-over right after one of them.
    public function escalateReadingHandOversFrom(Ledger $handOverReads, EscalateRecurringP1 $message, EscalationReviews $reviews): void
    {
        $this->escalationHandler($reviews, $this->locks, $handOverReads)($message);
    }

    public function escalationsOfChange(?Ledger $ledger = null): EscalationsOfChange
    {
        return $this->escalationsOfChangeOn($this->entities, $ledger ?? $this->ledger);
    }

    // The application's queue, because the round's workflow, taken from the container, queues the judging through the application's bus.
    /**
     * @return list<DecideRound>
     */
    public function judgings(): array
    {
        $queue = $this->container->get('messenger.transport.async');
        assert($queue instanceof InMemoryTransport);

        return array_values(array_filter(array_map(static fn (Envelope $sent): object => $sent->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof DecideRound));
    }

    // An empty in-memory failure transport and the round's ledger, so a test that waits on a round sees a failed judging only once its failure is recorded.
    public function noFailedJudgings(): FailedVerdictSteps
    {
        return new FailedVerdictSteps(new InMemoryTransport(), $this->ledger, $this->ledgerPayloads());
    }

    public function failedJudgingRecorder(MessageBusInterface $commands, LoggerInterface $logger): RecordFailedVerdictStepHandler
    {
        return new RecordFailedVerdictStepHandler($this->transactions(), $this->roundLedger($this->ledger), $this->noFailedJudgings(), $this->storedFindingsOn($this->entities), $this->recordRecurringP1s($this->ledger), $commands, $logger, $this->liveProgress($this->entities), $this->reviewSlots());
    }

    // The watcher's own end of a round, so a judging frees the review slot of the started round that names it.
    public function reviewSlots(): ReviewSlots
    {
        return new ReviewSlots($this->entities, new LockFactory(new InMemoryStore()), 1, new StalledRounds(), $this->deployAdmission);
    }

    public function indexing(MemoryIndex $memory): IndexResolvedFindingsHandler
    {
        return new IndexResolvedFindingsHandler($this->rounds($this->entities), $this->storedFindingsOn($this->entities), $memory, $this->log);
    }

    /**
     * @return list<IndexResolvedFindings>
     */
    public function indexings(): array
    {
        $queue = $this->container->get('messenger.transport.async');
        assert($queue instanceof InMemoryTransport);

        return array_values(array_filter(array_map(static fn (Envelope $sent): object => $sent->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof IndexResolvedFindings));
    }

    public function failedMessages(?Ledger $ledger = null): BlockReviewerOfFailedMessage
    {
        return new BlockReviewerOfFailedMessage($this->leases($this->entities, $ledger), $this->rounds($this->entities, $ledger), $this->checkoutsOn($this->entities), $this->log);
    }

    // Another worker: its own connection and entity manager, as another messenger:consume process has; its ledger is in memory because the Doctrine ledger writes through the first connection.
    public function secondWorker(Vendor $vendor): SecondWorker
    {
        $entities = new EntityManager(DriverManager::getConnection($this->entities->getConnection()->getParams()), $this->entities->getConfiguration());
        $ledger = new InMemoryLedger();

        return new SecondWorker($this->worker($entities, $vendor, $ledger), $entities, $ledger);
    }

    // A round on its own connection that looked for the change's ledger before another round of the change committed it, the order in which two first rounds of a change meet; its ledger is in memory because the Doctrine ledger writes through the first connection.
    public function startWhileAnotherRoundCommitsAfterItsFirstLook(int $reviewers): string
    {
        $this->useWalOnSqlite();
        $another = fn (): ReviewRound => $this->start(1);
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([new AfterFirstLookAt('change_findings', $another)]));
        $entities = new EntityManager($connection, $this->entities->getConfiguration());
        $command = new RunReviewRound(new ReviewTarget($this->subject(), $this->identityAt(SampleIdentity::HEAD, $reviewers)), $this->panelOf($reviewers), new RequestedRound(self::CHANGE));

        $ledger = $this->roundLedger(new InMemoryLedger());

        return new RunReviewRoundHandler(new RoundOpening($this->rounds($entities), $ledger, $this->bus), $this->guard(), $this->proxy)($command);
    }

    // One reviewer, opened by another worker on the entity manager the test hands in; its ledger is in memory because the Doctrine ledger writes through the fixture's own connection.
    public function startByAnotherWorker(EntityManagerInterface $entities, string $change): string
    {
        $ledger = new InMemoryLedger();

        return new RunReviewRoundHandler(new RoundOpening($this->rounds($entities, $ledger), $this->roundLedger($ledger), new RecordingBus()), $this->guard(), $this->proxy)($this->commandFor($change, 1));
    }

    public function findingStore(): StoredFindings
    {
        return $this->storedFindingsOn($this->entities);
    }

    public function transactions(): ReviewRounds
    {
        return $this->rounds($this->entities);
    }

    // Reviewed, judged and published at the clock's time, so a test places a published verdict of the head before or after another event by moving the clock.
    public function publishedAtHead(string $change, string $head): void
    {
        $this->publish($this->commandAt($change, $head, 2), new VerdictPerRole([]), HeadStatus::Pending);
    }

    // As publishedAtHead(), on a round the test writes and with the verdict its vendor gives, so a test can publish a finding on a pull request of its own project.
    public function publish(RunReviewRound $command, Vendor $vendor, HeadStatus $status): void
    {
        $sent = count($this->bus->messages);
        $judged = count($this->judgings());
        $round = $this->startWith($command, $this->bus);
        foreach (array_slice($this->bus->messages, $sent) as $message) {
            $this->deliver($message, $vendor);
        }
        foreach (array_slice($this->judgings(), $judged) as $message) {
            $this->judge($vendor)($message);
        }

        $this->transactions()->recordPublication($this->round($round), $status, OwnerFindings::None);
    }

    public function latestStatus(): StoredLatestRoundStatus
    {
        return new StoredLatestRoundStatus($this->transactions(), new WatchedHeads($this->ledger), new ListedHeads($this->entities), new StoredParkedQuestions($this->entities->getConnection()), $this->landingBoards(), $this->unjudgedRounds());
    }

    // On the fixture's clock, so a test ends a round's wait by moving it.
    public function unjudgedRounds(): UnjudgedRounds
    {
        return new UnjudgedRounds($this->noFailedJudgings(), new StoredRoundStalls($this->entities, $this->clock, new UpperWait()));
    }

    // Over another ledger when a test hands one in, because a test of failing reads scripts them there.
    public function changeRequests(?Ledger $ledger = null): StoredChangeRequests
    {
        $ledger ??= $this->ledger;
        $judged = new RoundLedgerReading($ledger, $this->ledgerPayloads(), new ConfiguredPrices([]));

        return new StoredChangeRequests($this->transactions(), new VerdictForTheLoop(new StoredVerdicts($this->serializer), $this->findingStore(), $judged, new ChangeDecision()), $ledger, $this->ledgerPayloads(), $this->findingStore(), $judged, $this->landingBoards(), $this->budgetHandOffs($ledger));
    }

    public function budgetHandOffs(?Ledger $ledger = null): BudgetHandOffs
    {
        return new BudgetHandOffs($ledger ?? $this->ledger, $this->roundLedger($ledger ?? $this->ledger), $this->container->get('command.bus'), $this->clock);
    }

    // The hand-offs the judgings queued on the application's queue, because the test delivers them as a worker would.
    /**
     * @return list<HandBudgetHeadToLanding>
     */
    public function queuedHandOffs(): array
    {
        $queue = $this->container->get('messenger.transport.async');
        assert($queue instanceof InMemoryTransport);

        return array_values(array_filter(array_map(static fn (Envelope $sent): object => $sent->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof HandBudgetHeadToLanding));
    }

    // A new handler on every delivery, because a restarted worker has one too, on the landing queue the test looks at.
    public function handOff(HandBudgetHeadToLanding $message, LandingQueue $landing): void
    {
        $exclusions = new LandingExclusions($this->modes, $this->transactions(), $this->verdictsForTheLoop(), new WatchedHeads($this->ledger), $this->escalationsOfChange());

        new HandBudgetHeadToLandingHandler($this->transactions(), new ChangePublications($this->locks), new PublishedReviews($this->modes, new HandedOverChanges($this->ledger)), new ListedHeads($this->entities), $exclusions, $this->budgetHandOffs(), $landing)($message);
    }

    public function verdictsForTheLoop(): VerdictForTheLoop
    {
        return new VerdictForTheLoop(new StoredVerdicts($this->serializer), $this->findingStore(), new RoundLedgerReading($this->ledger, $this->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
    }

    // One whole pass of the watcher, the listing and then the read of the owner's decision, because the hand-off waits for both.
    public function list(string $change, string $head, ?DateTimeImmutable $updatedAt = null): void
    {
        $listed = new OpenChange(new ChangeId($change), new CommitId($head), $updatedAt ?? $this->clock->now());
        $this->listOnly($listed);
        $this->seenListings()->markOwnerRead('alpha', $listed);
    }

    // Stored as the watcher's listing does, because the hand-off takes the address as the forge spells it.
    public function listOnly(OpenChange $listed): void
    {
        $this->entities->clear();
        $this->seenListings()->record('alpha', [$listed], null);
        $this->seenListings()->markListed('alpha', $this->clock->now());
    }

    // On its own connection and entity manager, because a round another messenger:consume process writes is not in this fixture's identity map.
    public function anotherWorkersRounds(): ReviewRounds
    {
        return $this->rounds(new EntityManager(DriverManager::getConnection($this->entities->getConnection()->getParams()), $this->entities->getConfiguration()), new InMemoryLedger());
    }

    public function transactionsOn(EntityManagerInterface $entities): ReviewRounds
    {
        return $this->rounds($entities);
    }

    // On a clock the test controls, so a test can make the clock go back between two ids.
    public function transactionsAt(ClockInterface $clock): ReviewRounds
    {
        return new ReviewRounds($this->entities, $clock, $this->storedFindingsOn($this->entities), $this->roundLedger($this->ledger));
    }

    public function round(string $id): ReviewRound
    {
        $this->entities->clear();
        $round = $this->entities->find(ReviewRound::class, Uuid::fromString($id));
        assert($round instanceof ReviewRound);

        return $round;
    }

    public function reviewer(string $id): RoundReviewer
    {
        $this->entities->clear();
        $reviewer = $this->entities->find(RoundReviewer::class, Uuid::fromString($id));
        assert($reviewer instanceof RoundReviewer);

        return $reviewer;
    }

    public function machine(string $id): WorkflowInterface
    {
        $machine = $this->container->get($id);
        assert($machine instanceof WorkflowInterface);

        return $machine;
    }

    public function ledger(): Ledger
    {
        return $this->ledger;
    }

    public function ownerPlaces(): OwnerPlaces
    {
        return new OwnerPlaces($this->ledger, new LockFactory(new InMemoryStore()), $this->headsBeforeTheOwner(), $this->pushesBeforeTheOwner(), new PrioritizedTasks(), new PrioritizedTasks(), 3);
    }

    // Of a second project too, because the cap counts the held pushes of the whole install.
    public function pushesBeforeTheOwner(PrioritizedTasks $tasks = new PrioritizedTasks(), ?Ledger $ledger = null): PushesBeforeTheOwner
    {
        return new PushesBeforeTheOwner(new HeldPushWaits($ledger ?? $this->ledger), new StoredParkedQuestions($this->entities->getConnection()), $tasks, ['alpha' => [], 'beta' => []]);
    }

    // Of the project every round of the fixture belongs to, because a head of a project nobody watches never waits.
    public function headsBeforeTheOwner(?Ledger $ledger = null): HeadsBeforeTheOwner
    {
        $ledger ??= $this->ledger;
        $later = new LaterRounds($this->transactions(), $this->unjudgedRounds(), $this->verdictsForTheLoop());

        return new HeadsBeforeTheOwner(new ListedHeads($this->entities), new WatchedHeads($ledger), new CiOfAskedHeads($ledger), new StoredOwedReads($this->entities), new StoredParkedQuestions($this->entities->getConnection()), $this->transactions(), $later, $this->verdictsForTheLoop(), $ledger, ['alpha' => []]);
    }

    // The owner_asked line of a protected head as OwnerAsks appends it, without a subject, so every test reads the one ledger format the publisher writes.
    public function askTheOwnerAt(string $change, string $head, string $round): void
    {
        $payload = ['project' => 'alpha', 'change' => $change, 'head' => $head, 'round' => $round, 'paths' => ['bin/check'], 'unreadable' => null, 'cause' => OutcomeCause::ProtectedPaths->value];
        Assert::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->succeeded());
    }

    // Over another ledger when a test hands one in, because a test of a refused record scripts the refusal there.
    public function recordingLedger(?Ledger $ledger = null): RoundLedger
    {
        return $this->roundLedger($ledger ?? $this->ledger);
    }

    public function ledgerPayloads(): LedgerPayloads
    {
        return new LedgerPayloads($this->serializer);
    }

    /**
     * @return list<LedgerEventKind>
     */
    public function ledgerKinds(): array
    {
        return array_values(array_map(static fn (RecordedEvent $event): LedgerEventKind => $event->event->kind, iterator_to_array($this->ledger->readInOrder())));
    }

    // WAL, because there a reader does not block the other round's commit but keeps the snapshot from before it, as concurrent workers on SQLite meet it; other engines refuse the pragma and read committed rows already.
    public function useWalOnSqlite(): void
    {
        $connection = $this->entities->getConnection();

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA journal_mode=WAL');
        }
    }

    public function leases(EntityManagerInterface $entities, ?Ledger $ledger = null): ReviewerLeases
    {
        $moves = new ReviewerMoves($this->machine('state_machine.reviewer'), $this->roundLedger($ledger ?? $this->ledger), $this->serializer, new StopRequests($ledger ?? $this->ledger, $this->ledgerPayloads()));

        return new ReviewerLeases($entities, $moves, $this->clock);
    }

    public function substituteTurns(EntityManagerInterface $entities, ?Ledger $ledger = null): SubstituteTurns
    {
        $reading = new RoundLedgerReading($ledger ?? $this->ledger, $this->ledgerPayloads(), new ConfiguredPrices([]));

        return new SubstituteTurns(new ReviewerPanels($entities), $this->leases($entities, $ledger), new CertainRejection(new StoredVerdicts($this->serializer), $reading, new ReviewedHeads($this->rounds($entities, $ledger), $reading), new ChangeDecision(), new ChangeText(new DiffPaths()), new UntouchedFileQuotes(new DiffPaths())));
    }

    private function escalationHandler(EscalationReviews $reviews, LockFactory $locks, Ledger $handOverReads): EscalateRecurringP1Handler
    {
        $agent = new EscalationAgent(new EscalationPrompt(new Fence()), new VerdictPerRole(), $reviews, $this->container->get(Redactor::class));
        $rounds = $this->rounds($this->entities);
        $recorded = $this->escalationsOfChangeOn($this->entities, $this->ledger, $handOverReads);

        return new EscalateRecurringP1Handler($rounds, new EscalationRequests($this->storedFindingsOn($this->entities)), $this->keptVerdicts(), $agent, $this->roundLedger($this->ledger), $recorded, new HolderReReviews($rounds, $this->ledger, $this->ledgerPayloads(), $this->reviewStarts), $locks, $this->rejectedFindings(), $this->deployAdmission, $this->proxy);
    }

    private function escalationsOfChangeOn(EntityManagerInterface $entities, Ledger $ledger, ?Ledger $handOverReads = null): EscalationsOfChange
    {
        return new EscalationsOfChange($this->rounds($entities), new KeptVerdicts($entities, $this->clock), $ledger, $this->ledgerPayloads(), new StandingHandOvers($handOverReads ?? $ledger, $this->ledgerPayloads()), new BudgetHandOvers($this->ledgerPayloads()));
    }

    private function reviewerVerdicts(EntityManagerInterface $entities, Ledger $ledger): ReviewerVerdicts
    {
        return new ReviewerVerdicts($this->leases($entities, $ledger), $this->rounds($entities, $ledger), $this->liveProgress($entities), $entities);
    }

    private function checkoutsOn(EntityManagerInterface $entities): EndedRoundCheckouts
    {
        return new EndedRoundCheckouts(new ReviewerPanels($entities), $this->discards, $this->log);
    }

    private function keptReviews(EntityManagerInterface $entities, Ledger $ledger): KeptReviews
    {
        $rounds = $this->rounds($entities, $ledger);
        $reading = new RoundLedgerReading($ledger, $this->ledgerPayloads(), new ConfiguredPrices([]));

        return new KeptReviews($rounds, new StoredVerdicts($this->serializer), $reading, new SettledHeads($rounds, $reading, new EscalatedHeads($ledger, $this->ledgerPayloads(), new StandingHandOvers($ledger, $this->ledgerPayloads())), new WatchedHeads($ledger)));
    }

    // The real board on the fixture's own database, so a head a test hands to landing is seen where the review reads it.
    private function landingBoards(): StoredLandingBoards
    {
        return new StoredLandingBoards(new LandingSlots($this->entities->getConnection()), LedgerLandingOrder::over($this->ledger));
    }

    private function seenListings(): SeenListings
    {
        return new SeenListings($this->entities, $this->locks);
    }

    private function subject(): ReviewSubject
    {
        return new ReviewSubject('alpha', $this->checkoutRoot, self::TASK, self::DIFF);
    }

    private function startWith(RunReviewRound $command, MessageBusInterface $queue): string
    {
        return $this->startHandlerOn($queue)($command);
    }

    private function commandAt(string $change, string $head, int $reviewers): RunReviewRound
    {
        return new RunReviewRound(new ReviewTarget($this->subject(), $this->identityAt($head, $reviewers)), $this->panelOf($reviewers), new RequestedRound($change));
    }

    private function rounds(EntityManagerInterface $entities, ?Ledger $ledger = null): ReviewRounds
    {
        return new ReviewRounds($entities, $this->clock, $this->storedFindingsOn($entities), $this->roundLedger($ledger ?? $this->ledger));
    }

    private function roundLedger(Ledger $ledger): RoundLedger
    {
        return new RoundLedger($ledger, $this->modes, $this->serializer, new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'anthropic', 'model' => self::MODEL, 'substitutes' => [['provider' => 'openai', 'model' => self::SUBSTITUTE_MODEL]]]]]], []), $this->container->get(Redactor::class), new FindingKeys(), new SettledCode());
    }

    private function storedFindingsOn(EntityManagerInterface $entities): StoredFindings
    {
        return new StoredFindings($entities, $this->serializer, $this->machine('state_machine.review_round'));
    }

    private function panelOf(int $reviewers): Panel
    {
        $members = array_map(
            static fn (int $number): PanelReviewer => new PanelReviewer(new ReviewerRole('role-'.$number, 'Look at part '.$number.'.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1),
            range(1, $reviewers),
        );

        return new Panel($members, QuorumPolicy::All);
    }
}
