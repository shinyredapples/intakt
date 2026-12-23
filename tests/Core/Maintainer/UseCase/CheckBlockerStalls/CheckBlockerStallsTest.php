<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\CheckBlockerStalls;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\LockedTaskRuns;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockersChanged;
use Intakt\Core\Maintainer\Contract\StallHold;
use Intakt\Core\Maintainer\Infrastructure\LedgerStalledBlockers;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\BlockerStallReading;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\BlockerStallSchedule;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\CheckBlockerStalls;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\CheckBlockerStallsHandler;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\HoldingFindings;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\Infrastructure\StoredHoldingFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\StoredOwedReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\FailedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadBackOff;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\Notices;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\RecurringMessage;

// The numbers #4870 to #4872 are labels only, because the check is proven on fixture data shaped like the advisory case and not on its records (#5473, decision 2).
#[Group('persistence')]
#[CoversClass(CheckBlockerStallsHandler::class)]
#[CoversClass(BlockerStallReading::class)]
#[CoversClass(BlockerStallSchedule::class)]
#[UsesClass(CheckBlockerStalls::class)]
#[UsesClass(LedgerStalledBlockers::class)]
#[UsesClass(StalledBlocker::class)]
#[UsesClass(StallHold::class)]
#[UsesClass(StoredHoldingFindings::class)]
#[UsesClass(LedgerMarkedBlockers::class)]
#[UsesClass(LockedTaskRuns::class)]
#[UsesClass(WatchedHeads::class)]
#[UsesClass(StoredOwedReads::class)]
#[UsesClass(HeadCiObservations::class)]
#[UsesClass(HeadBackOff::class)]
#[UsesClass(FailedHeads::class)]
#[UsesClass(PendingHeads::class)]
final class CheckBlockerStallsTest extends KernelTestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';
    private const string OTHER = 'https://github.com/acme/widget/pull/4872';

    private RoundFixture $fixture;

    private LockFactory $locks;

    private BufferingLogger $log;

    /** @var list<Notice> */
    private array $notices = [];

    private int $changes = 0;

    private ?WatchedHeads $watched = null;

    public function testABlockerMergedAtMinute20RaisesNoOwnerAction(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(20);
        $this->check();
        $this->noLongerListed();
        $this->minutesPass(20);

        $this->check();

        self::assertSame([[], [], 0], [$this->standing(), $this->notices, $this->changes]);
    }

    public function testAGreenBlockerHeldByOneOpenFindingFor30MinutesRaisesAnOwnerActionWithTheFindingAndTheLink(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);

        $this->check();

        self::assertSame([[self::FIX, 'P2: Fix the guard.', '2026-10-30T12:00:00+00:00', '2026-10-30T12:30:00+00:00']], $this->standing());
        self::assertSame(['Blocker #4871 of alpha is held by an open finding, P2: Fix the guard. '.self::FIX], array_column($this->notices, 'message'));
        self::assertSame(1, $this->changes);
    }

    public function testABlockerASecondShortOf30MinutesRaisesNothing(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->fixture->clock->sleep(30 * 60 - 1);

        $this->check();

        self::assertSame([], $this->standing());
    }

    #[DataProvider('work')]
    public function testWorkOnABlockerKeepsItOffTheListAndTakesAStandingOneAway(string $work): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $this->check();
        self::assertCount(1, $this->standing());

        $running = $this->starts($work);
        $this->check();
        self::assertSame([[], 2], [$this->standing(), $this->changes]);

        $this->check();
        self::assertSame([[], 2], [$this->standing(), $this->changes], 'A check that changes nothing publishes nothing.');
        unset($running);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function work(): iterable
    {
        yield 'a review' => ['review'];
        yield 'a build or rework of its issue' => ['rework'];
        yield 'a CI run' => ['ci'];
    }

    #[DataProvider('readsThatSayNothing')]
    public function testACiRunTheWatcherCannotReadYetStillCountsAsRunning(Closure $read): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $this->check();
        $open = $this->ciRerunRead();
        $network = new ScriptedConnectivity();
        $container = self::getContainer();
        $backOff = new HeadBackOff($container->get(FailedHeads::class), $container->get(PendingHeads::class), $container->get('doctrine'), new RecordingLogger(), $network);

        $backOff->tryAlone('alpha', $open, static fn () => $read($network));
        $this->minutesPass(60);
        $this->check();
        self::assertSame([[], 2], [$this->standing(), $this->changes]);

        new HeadCiObservations($this->fixture->entities, $this->fixture->clock)->observe('alpha', new HeadDecision($open, HeadAdmission::Green));
        $this->check();
        self::assertSame([self::FIX], array_column($this->standing(), 0), 'A green read ends the run.');
    }

    /**
     * @return iterable<string, array{Closure(ScriptedConnectivity): never}>
     */
    public static function readsThatSayNothing(): iterable
    {
        yield 'a failed read' => [static fn (ScriptedConnectivity $network): never => throw new RuntimeException('The CI endpoint failed.')];
        yield 'a rate-limit wait' => [static fn (ScriptedConnectivity $network): never => throw new ForgeRateLimited(new DateTimeImmutable('2030-01-01T00:00:00Z'))];
        yield 'a network outage' => [static function (ScriptedConnectivity $network): never {
            $network->answer = Reachability::Offline;

            throw new RuntimeException('The network is down.');
        }];
    }

    public function testAMergedBlockerLeavesTheList(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $this->check();

        $this->noLongerListed();
        $this->check();

        self::assertSame([], $this->standing());
    }

    public function testANewHeadEndsTheStallAndStartsItsOwn30Minutes(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $this->check();

        $this->seen(self::FIX)->see($this->open(self::FIX, SampleIdentity::NEW_HEAD));
        $this->fixture->entities->flush();
        $this->marked(self::FIX, SampleIdentity::NEW_HEAD);
        $this->publishedWithOneFinding(self::FIX, SampleIdentity::NEW_HEAD);
        $this->minutesPass(29);
        $this->check();
        self::assertSame([], $this->standing());

        $this->minutesPass(1);
        $this->check();
        self::assertSame([[self::FIX, 'P2: Fix the guard.', '2026-10-30T12:30:00+00:00', '2026-10-30T13:00:00+00:00']], $this->standing());
    }

    // The older head's confirmation read the forge so slowly that its mark came after the one of the head that replaced it.
    public function testALateMarkOfAReplacedHeadHidesNoStallOfTheListedHead(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->marked(self::FIX, SampleIdentity::NEW_HEAD);
        $this->minutesPass(30);

        $this->check();

        self::assertSame([self::FIX], array_column($this->standing(), 0));
    }

    public function testAnotherFindingWithTheSameWordsIsItsOwnStallWithItsOwnNotice(): void
    {
        $this->greenBlocker();
        $this->minutesPass(30);
        $this->check(findings: $this->naming(['F1']));
        $this->check(findings: $this->naming(['F2']));

        self::assertCount(1, $this->standing());
        self::assertSame(2, $this->changes);
        self::assertCount(2, array_unique(array_map(static fn (Notice $notice): string => $notice->key(), $this->notices)));
        self::assertCount(1, array_unique(array_column($this->notices, 'message')));
    }

    public function testABlockerWhoseStoredRoundCannotBeReadLeavesTheNextOneChecked(): void
    {
        $this->greenBlocker();
        $this->greenBlocker(self::OTHER, 4869);
        $this->minutesPass(30);

        $this->check(findings: $this->naming([null, 'F1']));

        self::assertSame([[self::OTHER], 1], [array_column($this->standing(), 0), $this->changes]);
        self::assertCount(1, $this->log->cleanLogs());
    }

    public function testASecondCheckOfTheSameStallKeepsTheOneOwnerAction(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $this->check();
        $first = $this->standing();
        $this->minutesPass(5);

        $this->check();

        self::assertSame([$first, 1], [$this->standing(), $this->changes]);
        self::assertCount(1, [...$this->fixture->ledger()->readOfKind(LedgerEventKind::BlockerStalled)]);
        self::assertCount(1, array_unique(array_map(static fn (Notice $notice): string => $notice->key(), $this->notices)), 'One key, so the owner is pushed once.');
    }

    public function testAGreenBlockerThatNoReviewApprovedRaisesAnOwnerActionNamingTheMissingApprovalAndTheLink(): void
    {
        $this->greenBlocker();
        $this->minutesPass(30);

        $this->check();

        self::assertSame([[self::FIX, 'missing_approval', '2026-10-30T12:00:00+00:00', '2026-10-30T12:30:00+00:00']], $this->standing());
        self::assertSame(['Blocker #4871 of alpha is held by a missing approval '.self::FIX], array_column($this->notices, 'message'));
    }

    public function testAProtectedHeadIsHeldByAMissingApprovalUntilTheOwnerApprovesIt(): void
    {
        $this->greenBlocker();
        $round = $this->approved();
        $this->fixture->transactions()->recordPublication($this->fixture->round($round), HeadStatus::Pending, OwnerFindings::None);
        $this->line(LedgerEventKind::OwnerAsked, ['round' => $round]);
        $this->minutesPass(30);

        $this->check();
        self::assertSame([[self::FIX, 'missing_approval', '2026-10-30T12:00:00+00:00', '2026-10-30T12:30:00+00:00']], $this->standing());
        self::assertSame(['Blocker #4871 of alpha is held by a missing approval '.self::FIX], array_column($this->notices, 'message'));

        $this->line(LedgerEventKind::OwnerApprovedHead, ['round' => $round]);
        $this->check();
        self::assertSame([], $this->standing());
    }

    public function testAnApprovedGreenBlockerRaisesNothing(): void
    {
        $this->greenBlocker();
        $this->approved();
        $this->minutesPass(60);

        $this->check();

        self::assertSame([[], []], [$this->standing(), $this->notices]);
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('redReads')]
    public function testABlockerWhoseCheckTurnedRedRaisesAnOwnerActionNamingTheRedCheckAndTheLink(array $fields): void
    {
        $this->greenBlocker();
        $this->approved();
        $this->turnsRed($fields);
        $this->minutesPass(30);

        $this->check();

        self::assertSame([[self::FIX, 'red_check', '2026-10-30T12:00:00+00:00', '2026-10-30T12:30:00+00:00']], $this->standing());
        self::assertSame(['Blocker #4871 of alpha is held by a red check '.self::FIX], array_column($this->notices, 'message'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function redReads(): iterable
    {
        yield 'a failed run' => [[]];
        yield 'a cancelled run nothing replaced' => [['cause' => 'ci_cancelled']];
    }

    public function testARedCheckIsNamedBeforeAnOpenFinding(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->turnsRed();
        $this->minutesPass(30);

        $this->check();

        self::assertSame(['red_check'], array_column($this->standing(), 1));
    }

    #[DataProvider('work')]
    public function testWorkKeepsARedCheckOffTheList(string $work): void
    {
        $this->greenBlocker();
        $this->turnsRed();
        $this->minutesPass(30);
        $running = $this->starts($work);

        $this->check();

        self::assertSame([], $this->standing());
        unset($running);
    }

    public function testARunningReviewKeepsAMissingApprovalOffTheList(): void
    {
        $this->greenBlocker();
        $this->minutesPass(30);
        $this->starts('review');

        $this->check();

        self::assertSame([], $this->standing());
    }

    public function testAGreenRerunOfTheSameHeadEndsTheRedCheckStall(): void
    {
        $this->greenBlocker();
        $this->approved();
        $this->turnsRed();
        $this->minutesPass(30);
        $this->check();
        self::assertCount(1, $this->standing());

        new HeadCiObservations($this->fixture->entities, $this->fixture->clock)->observe('alpha', new HeadDecision($this->open(self::FIX, SampleIdentity::HEAD), HeadAdmission::Green));
        $this->check();

        self::assertSame([], $this->standing());
    }

    public function testAStallWhoseHoldChangesIsRaisedOnceMoreWithItsOwnNotice(): void
    {
        $this->greenBlocker();
        $this->minutesPass(30);
        $this->check();
        $this->turnsRed();

        $this->check();
        $this->check();

        self::assertSame([['red_check'], 2], [array_column($this->standing(), 1), $this->changes]);
        self::assertCount(2, array_unique(array_map(static fn (Notice $notice): string => $notice->key(), $this->notices)));
    }

    public function testARerunRecordedWhileARedCheckIsReadRaisesNoMissingApproval(): void
    {
        $this->greenBlocker();
        $this->turnsRed();
        $this->minutesPass(30);

        $this->watched = new WatchedHeads($this->ledgerWithARerunAfterTheFirstCiRead());

        $this->check();

        self::assertSame(['red_check'], array_column($this->standing(), 1));
        self::assertSame(['Blocker #4871 of alpha is held by a red check '.self::FIX], array_column($this->notices, 'message'));

        $this->check();
        self::assertSame([], $this->standing(), 'The next check reads the rerun as work.');
    }

    // The id comes from a reviewer's answer, so it can spell the name of another hold.
    public function testAFindingWhoseIdReadsLikeAnotherHoldKeepsItsOwnNotice(): void
    {
        $this->greenBlocker();
        $this->minutesPass(30);
        $this->check();

        $this->check(findings: $this->naming(['missing_approval']));

        self::assertSame(['P2: Fix the guard.'], array_column($this->standing(), 1));
        self::assertCount(2, array_unique(array_map(static fn (Notice $notice): string => $notice->key(), $this->notices)));
    }

    public function testAFindingIsNamedOnOneShortRedactedLineWithoutControlCharacters(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding(text: "Close\n\x1b[31mthe\u{202E} hole ".str_repeat('x', 200));
        $this->minutesPass(30);
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace('hole', '[redacted]', $text));

        $this->check(redactor: $redactor);

        self::assertSame('P2: Close [31mthe [redacted] '.str_repeat('x', 94).'…', $this->standing()[0][1]);
    }

    public function testABlockerWhoseReadFailsIsLoggedAndTheNextOneIsStillChecked(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->greenBlocker(self::OTHER, 4869);
        $this->publishedWithOneFinding(self::OTHER);
        $this->minutesPass(30);
        $failing = self::createStub(PersistingStoreInterface::class);
        $calls = 0;
        $failing->method('save')->willReturnCallback(static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new LockAcquiringException('The lock store is down.');
            }
        });

        $this->check(new LockFactory($failing));

        self::assertSame([self::OTHER], array_column($this->standing(), 0));
        self::assertSame([['error', 'Could not check a blocker for a stall.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $this->log->cleanLogs()));
    }

    public function testACheckThatFindsAnotherOneRunningDoesNothing(): void
    {
        $this->greenBlocker();
        $this->publishedWithOneFinding();
        $this->minutesPass(30);
        $other = $this->locks->createLock(CheckBlockerStallsHandler::LOCK);
        self::assertTrue($other->acquire());

        $this->check();

        self::assertSame([], $this->standing());
    }

    public function testTheCheckRunsEveryMinute(): void
    {
        $messages = new BlockerStallSchedule()->getSchedule()->getRecurringMessages();

        self::assertEquals([RecurringMessage::every('1 minute', new CheckBlockerStalls())->getTrigger()], array_map(static fn (RecurringMessage $message): object => $message->getTrigger(), $messages));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->log = new BufferingLogger();
    }

    private function greenBlocker(string $change = self::FIX, int $issue = 4870): void
    {
        $this->fixture->entities->persist(new SeenChange('alpha', $change, $this->open($change, SampleIdentity::HEAD)));
        $this->fixture->entities->flush();
        $this->marked($change, SampleIdentity::HEAD, $issue);
    }

    private function publishedWithOneFinding(string $change = self::FIX, string $head = SampleIdentity::HEAD, string $text = 'Fix the guard.'): void
    {
        // With a requirement, because a later round lowers a new finding without one to a suggestion.
        $finding = new Finding('A', Severity::P2, 'src/A.php', 3, null, $text, FixableBy::Developer, false, 'The guard holds.', null);
        $this->published(new Verdict(Decision::Changes, [$finding], [], []), $change, $head);
    }

    private function approved(): string
    {
        return $this->published(new Verdict(Decision::Approve, [], [], []), self::FIX, SampleIdentity::HEAD);
    }

    // With the kept head and the watcher's own observation, because the red line alone does not count: a green rerun writes none.
    /**
     * @param array<string, string> $fields
     */
    private function turnsRed(array $fields = []): void
    {
        $open = $this->open(self::FIX, SampleIdentity::HEAD);
        self::getContainer()->get(PendingHeads::class)->enqueue('alpha', [$open]);
        new HeadCiObservations($this->fixture->entities, $this->fixture->clock)->observe('alpha', new HeadDecision($open, HeadAdmission::Red));
        $this->line(LedgerEventKind::HeadRed, $fields);
    }

    /**
     * @param array<string, string> $fields
     */
    private function line(LedgerEventKind $kind, array $fields): void
    {
        $payload = json_encode(['project' => 'alpha', 'change' => self::FIX, 'head' => SampleIdentity::HEAD, ...$fields], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, $payload))->succeeded());
    }

    private function minutesPass(int $minutes): void
    {
        $this->fixture->clock->sleep($minutes * 60);
    }

    // The same words under each id, because a stall is told apart by the finding's id and not by its text; a null id stands for a stored round that cannot be read.
    /**
     * @param list<?string> $ids
     */
    private function naming(array $ids): HoldingFindings
    {
        $findings = self::createStub(HoldingFindings::class);
        $findings->method('mostSevereAt')->willReturnCallback(static function () use (&$ids): Finding {
            return new Finding(array_shift($ids) ?? throw new RecordedIdentityMalformed('The stored identity is no JSON.'), Severity::P2, 'src/A.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, null, null);
        });

        return $findings;
    }

    private function check(?LockFactory $buildLocks = null, ?Redactor $redactor = null, ?HoldingFindings $findings = null): void
    {
        $ledger = $this->fixture->ledger();
        $notices = self::createStub(Notices::class);
        $notices->method('send')->willReturnCallback(function (Notice $notice): null {
            $this->notices[] = $notice;

            return null;
        });
        $events = new EventDispatcher();
        $events->addListener(StalledBlockersChanged::class, function (): void {
            ++$this->changes;
        });
        $reading = new BlockerStallReading(new ListedHeads($this->fixture->entities), $findings ?? $this->holdingFindings($ledger), new LockedTaskRuns($buildLocks ?? $this->locks), $this->watched ?? new WatchedHeads($ledger), new StoredOwedReads($this->fixture->entities), $redactor ?? self::getContainer()->get(Redactor::class));

        new CheckBlockerStallsHandler(new LedgerMarkedBlockers($ledger, $this->log), $reading, new LedgerStalledBlockers($ledger, $this->log), $notices, $this->locks, $this->fixture->clock, $this->log, $events)();
    }

    // A stubbed read, because only one can put the rerun's line between two reads of the head's CI lines, which is the order to force.
    private function ledgerWithARerunAfterTheFirstCiRead(): Ledger
    {
        $ledger = $this->fixture->ledger();
        $reads = 0;
        $racing = self::createStub(Ledger::class);
        $racing->method('readOfKindsMentioning')->willReturnCallback(function (Mentions $texts, LedgerEventKind ...$kinds) use ($ledger, &$reads): RecordedEvents {
            $lines = $ledger->readOfKindsMentioning($texts, ...$kinds);

            if (in_array(LedgerEventKind::HeadRed, $kinds, true) && 1 === ++$reads) {
                $this->line(LedgerEventKind::HeadPending, ['read_again_at' => $this->fixture->clock->now()->modify('+1 minute')->format(DATE_ATOM)]);
            }

            return $lines;
        });

        return $racing;
    }

    private function noLongerListed(): void
    {
        $this->fixture->entities->remove($this->seen(self::FIX));
        $this->fixture->entities->flush();
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private function standing(): array
    {
        return array_map(
            static fn (StalledBlocker $stalled): array => [$stalled->change, $stalled->hold->finding ?? $stalled->hold->by->value, $stalled->greenAt->format(DATE_ATOM), $stalled->since->format(DATE_ATOM)],
            new LedgerStalledBlockers($this->fixture->ledger(), $this->log)->standingOldestFirst(),
        );
    }

    // Returned, because a lock that nobody holds any more frees itself.
    private function starts(string $work): mixed
    {
        if ('review' === $work) {
            return $this->fixture->startAtHead(self::FIX, SampleIdentity::HEAD);
        }

        if ('rework' === $work) {
            $build = $this->locks->createLock(BuildRun::runLockKeyOf('alpha', 4870), ttl: null);
            self::assertTrue($build->acquireRead());

            return $build;
        }

        return $this->ciRerunRead();
    }

    // With the kept head, because the line alone does not count as a run: the watcher must still owe the next read.
    private function ciRerunRead(): OpenChange
    {
        $open = $this->open(self::FIX, SampleIdentity::HEAD);
        self::getContainer()->get(PendingHeads::class)->enqueue('alpha', [$open]);
        $this->line(LedgerEventKind::HeadPending, ['read_again_at' => $this->fixture->clock->now()->modify('+1 minute')->format(DATE_ATOM)]);

        return $open;
    }

    private function seen(string $change): SeenChange
    {
        $seen = $this->fixture->entities->find(SeenChange::class, ['project' => 'alpha', 'change' => $change]);
        self::assertInstanceOf(SeenChange::class, $seen);

        return $seen;
    }

    private function open(string $change, string $head): OpenChange
    {
        return new OpenChange(new ChangeId($change), new CommitId($head), $this->fixture->clock->now());
    }

    private function marked(string $change, string $head, int $issue = 4870): void
    {
        new LedgerMarkedBlockers($this->fixture->ledger(), $this->log)->record(new MarkedBlocker('alpha', $issue, $change, $head, $this->fixture->clock->now()));
    }

    private function published(Verdict $verdict, string $change, string $head): string
    {
        $vendor = new VerdictPerRole([], null, $verdict);
        $delivered = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $round = $this->fixture->startAtHead($change, $head);
        foreach (array_slice($this->fixture->bus->messages, $delivered) as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach (array_slice($this->fixture->judgings(), $judged) as $judging) {
            $this->fixture->judge($vendor)($judging);
        }
        $this->fixture->transactions()->recordPublication($this->fixture->round($round), Decision::Approve === $verdict->verdict ? HeadStatus::Success : HeadStatus::Failure, OwnerFindings::None);

        return $round;
    }

    private function holdingFindings(Ledger $ledger): StoredHoldingFindings
    {
        $rounds = new RoundLedgerReading($ledger, $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), $rounds, new ChangeDecision());
        $requests = new StoredChangeRequests($this->fixture->transactions(), $verdicts, $ledger, $this->fixture->ledgerPayloads(), $this->fixture->findingStore(), $rounds);

        return new StoredHoldingFindings($this->fixture->transactions(), new StalledRounds(), $this->fixture->escalationsOfChange(), $requests, new WatchedHeads($ledger), $this->fixture->findingStore(), $rounds);
    }
}
