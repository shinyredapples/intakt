<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Contract\InstallWideFailures;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\FullDisk;
use Intakt\Core\Budget\Domain\ItemFailureRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineInstallWideFailures;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\HeadFault;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Disk\Contract\DiskFloor;
use Intakt\Core\Disk\Contract\DiskHold;
use Intakt\Core\Disk\Contract\FreeSpaceUnreadable;
use Intakt\Core\Disk\Contract\NewWorkHeld;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Watcher\Domain\HeadFailure;
use Intakt\Core\Watcher\Domain\PendingHead;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\FailedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenFindingsStillBeingWritten;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger as WatcherRecordingLogger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(FailedHeads::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(PendingHead::class)]
#[UsesClass(HeadFailure::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(HeldCredentialRedactor::class)]
#[UsesClass(HeldCredentials::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(LedgerFailingHeads::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(FailingHead::class)]
#[UsesClass(HeadFault::class)]
#[UsesClass(DoctrineInstallWideFailures::class)]
#[UsesClass(ItemFailureRecord::class)]
#[UsesClass(FullDisk::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
#[UsesClass(ForgeCredentialsRefused::class)]
#[UsesClass(NewWorkHeld::class)]
#[UsesClass(DiskHold::class)]
#[UsesClass(FreeSpaceUnreadable::class)]
#[UsesClass(HeadNotFetched::class)]
#[UsesClass(OpenFindingsStillBeingWritten::class)]
#[UsesClass(ReviewSlots::class)]
#[UsesClass(StartedRound::class)]
final class FailedHeadsTest extends KernelTestCase
{
    use AssertsLoggedErrors;

    // This name because config/services.yaml lists it among the held credentials, and this value because no secret shape matches it, so only the held-credential redaction can catch it.
    private const string HELD_NAME = 'OPENAI_COMPATIBLE_API_KEY';
    private const string HELD_VALUE = 'plainheldkeyvalue0123456789';
    private MockClock $clock;
    private EntityManagerInterface $entities;
    private PendingHeads $pending;
    private DoctrineHolds $holds;

    public function testTheSameHeadListedAgainWhileItsFourthFailureIsRecordedStaysDueWithoutFailures(): void
    {
        $old = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $listedAgain = RecordedForge::change('7', 'a', '2026-11-04T09:30:00Z');
        $this->pending->enqueue('alpha', [$old]);
        $this->pending->backOff(new HeadFailure('alpha', $old, 'RuntimeException: down'), 3, $this->clock->now());
        $pending = $this->pending;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(static function () use ($pending, $listedAgain): AppendResult {
            $pending->enqueue('alpha', [$listedAgain]);

            return AppendResult::appended(Uuid::v7());
        });

        $this->failedHeads($ledger)->backOff('alpha', $old, new RuntimeException('down'));

        self::assertCount(1, $this->pending->dueFor('alpha'));
        self::assertSame(0, $this->pending->failuresOf('alpha', $listedAgain));
    }

    public function testAHeldCredentialInAFailureMessageReachesNeitherTheLedgerNorTheCard(): void
    {
        $_SERVER[self::HELD_NAME] = self::HELD_VALUE;
        $head = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $ledger = new DashboardLedger();

        $this->failedHeads($ledger)->backOff('alpha', $head, new RuntimeException('401 Unauthorized for key '.self::HELD_VALUE));

        $cards = new LedgerFailingHeads($ledger)->now();
        self::assertCount(1, $cards);
        self::assertSame('RuntimeException: 401 Unauthorized for key [redacted]', $cards[0]->fault->cause);
        foreach ($ledger->readInOrder() as $recorded) {
            self::assertStringNotContainsString(self::HELD_VALUE, $recorded->event->payload);
        }
    }

    public function testAHeadClosedWhileItsStepWasInFlightGetsNoRetryCard(): void
    {
        $head = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $ledger = new DashboardLedger();
        new WatcherLedger($ledger)->headForgotten('alpha', $this->pending->forgetClosed('alpha')[0]);

        $this->failedHeads($ledger)->backOff('alpha', $head, new RuntimeException('CI read failed'));

        self::assertSame([], $this->pending->dueFor('alpha'));
        self::assertSame([], new LedgerFailingHeads($ledger)->now());
    }

    public function testAHeadClosedWhileItsFetchRanGetsNoWaitLine(): void
    {
        $head = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::never())->method('append');
        // Closed first, because a fetch that ends after the listing forgot the head records its wait in this order.
        $this->pending->forgetClosed('alpha');

        $this->failedHeads($ledger)->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));

        self::assertSame([], $this->pending->dueFor('alpha'));
    }

    public function testAHeadWaitingForItsHeadLongerThanHalfAnHourSinceItsFirstWaitIsLoggedAsAWarningAndStillCountsNoFailure(): void
    {
        // Listed an hour ago, so a warning counted from the listing would already show at the first wait.
        $head = RecordedForge::change('8', 'b', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            /** @var list<mixed> */
            public array $since = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
                $this->since[] = $context['waitingSince'] ?? null;
            }
        };
        $failedHeads = $this->failedHeadsWith(new DashboardLedger(), self::createStub(InstallWideFailures::class), $logger);
        $firstWait = $this->clock->now()->format(DATE_ATOM);

        $failedHeads->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));
        $this->clock->sleep(1800);
        $failedHeads->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));
        $this->clock->sleep(60);
        $failedHeads->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));

        self::assertSame([LogLevel::INFO, LogLevel::INFO, LogLevel::WARNING], $logger->levels);
        self::assertSame([$firstWait, $firstWait, $firstWait], $logger->since);
        self::assertSame(0, $this->pending->failuresOf('alpha', $head));
    }

    public function testANewListingOfTheHeadStartsItsWaitAnew(): void
    {
        $head = RecordedForge::change('8', 'b', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $failedHeads = $this->failedHeadsWith(new DashboardLedger(), self::createStub(InstallWideFailures::class), new NullLogger());
        $failedHeads->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));
        $this->clock->sleep(3600);
        $moved = RecordedForge::change('8', 'c', '2026-11-04T10:30:00Z');

        $this->pending->enqueue('alpha', [$moved]);
        $failedHeads->backOff('alpha', $moved, new ForgeReadFailed('missing', 0, new HeadNotFetched($moved->head)));

        self::assertEquals($this->clock->now(), $this->pending->waitingSince('alpha', $moved));
    }

    public function testAnEditOfThePullRequestThatKeepsItsCommitKeepsTheStartOfItsWait(): void
    {
        $head = RecordedForge::change('8', 'b', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            /** @var list<mixed> */
            public array $since = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
                $this->since[] = $context['waitingSince'] ?? null;
            }
        };
        $failedHeads = $this->failedHeadsWith(new DashboardLedger(), self::createStub(InstallWideFailures::class), $logger);
        $failedHeads->backOff('alpha', $head, new ForgeReadFailed('missing', 0, new HeadNotFetched($head->head)));
        $firstWait = $this->clock->now();
        $this->clock->sleep(1860);
        $edited = RecordedForge::change('8', 'b', '2026-11-04T09:31:00Z');

        $this->pending->enqueue('alpha', [$edited]);
        $failedHeads->backOff('alpha', $edited, new ForgeReadFailed('missing', 0, new HeadNotFetched($edited->head)));

        self::assertEquals($firstWait, $this->pending->waitingSince('alpha', $edited));
        self::assertSame([LogLevel::INFO, LogLevel::WARNING], $logger->levels);
        self::assertSame([$firstWait->format(DATE_ATOM), $firstWait->format(DATE_ATOM)], $logger->since);
    }

    public function testAHeadStillQueuedWhenItsStepFailsGetsARetryCard(): void
    {
        $head = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $ledger = new DashboardLedger();

        $this->failedHeads($ledger)->backOff('alpha', $head, new RuntimeException('CI read failed'));

        self::assertCount(1, new LedgerFailingHeads($ledger)->now());
        self::assertSame(1, $this->pending->failuresOf('alpha', $head));
    }

    public function testTheSameErrorOnASecondHeadWithinAnHourStartsTheFailureBackOff(): void
    {
        [$first, $second] = $this->twoQueuedHeads();
        $failedHeads = $this->failedHeads(new DashboardLedger());
        $failedHeads->backOff('alpha', $first, new RuntimeException('CI endpoint down'));
        $this->clock->sleep(3599);

        $failedHeads->backOff('alpha', $second, new RuntimeException('CI endpoint down'));

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
        self::assertLoggedError('error', 'The install-wide failure back-off started because two items failed with the same error within an hour.');
    }

    public function testTheSameErrorOnTheSameHeadAgainStartsNoFailureBackOff(): void
    {
        [$first] = $this->twoQueuedHeads();
        $failedHeads = $this->failedHeads(new DashboardLedger());
        $failedHeads->backOff('alpha', $first, new RuntimeException('CI endpoint down'));
        $this->clock->sleep(60);

        $failedHeads->backOff('alpha', $first, new RuntimeException('CI endpoint down'));

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testTheSameChangeInAnotherProjectIsAnotherHead(): void
    {
        $head = RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z');
        $this->pending->enqueue('alpha', [$head]);
        $this->pending->enqueue('beta', [$head]);
        $failedHeads = $this->failedHeads(new DashboardLedger());
        $failedHeads->backOff('alpha', $head, new RuntimeException('CI endpoint down'));

        $failedHeads->backOff('beta', $head, new RuntimeException('CI endpoint down'));

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
        self::assertLoggedError('error', 'The install-wide failure back-off started because two items failed with the same error within an hour.');
    }

    public function testRefusedForgeCredentialsOnOneHeadStartTheFailureBackOffAndStillBackTheHeadOff(): void
    {
        [$head] = $this->twoQueuedHeads();
        $refused = new ForgeReadFailed('GitHub answered 401 to a read.', previous: new ForgeCredentialsRefused());

        $this->failedHeads(new DashboardLedger())->backOff('alpha', $head, new RuntimeException('CI read failed', 0, $refused));

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
        self::assertSame(1, $this->pending->failuresOf('alpha', $head));
        self::assertLoggedError('error', "The install-wide failure back-off started because the forge refused Intakt's credentials.");
    }

    public function testAForgeReadFailureWithoutRefusedCredentialsOnOneHeadStartsNoFailureBackOff(): void
    {
        [$head] = $this->twoQueuedHeads();

        $this->failedHeads(new DashboardLedger())->backOff('alpha', $head, new ForgeReadFailed('GitHub answered 403 to a read.'));

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAHeadHeldByTheDiskWaitsAMinuteWithoutCountingAFailure(): void
    {
        [$head] = $this->twoQueuedHeads();
        $ledger = new DashboardLedger();

        $this->failedHeads($ledger)->backOff('alpha', $head, $this->diskHold());

        self::assertSame(0, $this->pending->failuresOf('alpha', $head));
        self::assertSame([], new LedgerFailingHeads($ledger)->now());
        self::assertNotContains($head->id->value, $this->dueAfter(59));
        self::assertContains($head->id->value, $this->dueAfter(1));
    }

    public function testAHeadWhoseReviewIsStillBeingPublishedWaitsAMinuteWithoutCountingAFailure(): void
    {
        [$head] = $this->twoQueuedHeads();
        $ledger = new DashboardLedger();
        $failedHeads = $this->failedHeads($ledger);
        $publishing = new OpenFindingsStillBeingWritten();

        self::assertTrue($failedHeads->isAWait($publishing));
        $failedHeads->backOff('alpha', $head, $publishing);

        self::assertSame(0, $this->pending->failuresOf('alpha', $head));
        self::assertSame([], new LedgerFailingHeads($ledger)->now());
        self::assertNotContains($head->id->value, $this->dueAfter(59));
        self::assertContains($head->id->value, $this->dueAfter(1));
    }

    public function testAHeadHeldByTheDiskAfterThreeFailuresInARowIsNotHandedOver(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 3, $this->clock->now());
        $ledger = new DashboardLedger();

        $this->failedHeads($ledger)->backOff('alpha', $head, $this->diskHold());

        self::assertSame(3, $this->pending->failuresOf('alpha', $head));
        self::assertSame([], new LedgerFailingHeads($ledger)->now());
    }

    public function testTwoHeadsHeldByTheDiskWithTheSameWordsStartNoFailureBackOff(): void
    {
        [$first, $second] = $this->twoQueuedHeads();
        $failedHeads = $this->failedHeads(new DashboardLedger());

        $failedHeads->backOff('alpha', $first, $this->diskHold());
        $failedHeads->backOff('alpha', $second, $this->diskHold());

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAnUnreadableDiskStillCountsAsAFailureOfTheHead(): void
    {
        [$head] = $this->twoQueuedHeads();

        $this->failedHeads(new DashboardLedger())->backOff('alpha', $head, new RuntimeException('the mirror was not updated', 0, new FreeSpaceUnreadable('var/mirrors', 'df failed')));

        self::assertSame(1, $this->pending->failuresOf('alpha', $head));
    }

    public function testAHeadHandedOverFreesTheReviewSlotOfItsRound(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->startedRoundOf($head);
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 3, $this->clock->now());

        $this->failedHeads(new DashboardLedger())->backOff('alpha', $head, new RuntimeException('down'));

        self::assertSame([true], $this->roundsEnded());
    }

    public function testAHandOverTheLedgerRefusesKeepsTheReviewSlotOfItsRoundHeld(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->startedRoundOf($head);
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 3, $this->clock->now());

        try {
            $this->failedHeads($this->refusingLedger())->backOff('alpha', $head, new RuntimeException('down'));
            self::fail('The refused hand-over was swallowed.');
        } catch (WatcherEventNotRecorded) {
            // Expected: the hand-over rolls back, so its end of the round does too.
        }

        self::assertSame([false], $this->roundsEnded());
        self::assertLoggedError('error', 'The install-wide failure back-off started because a hand-over failed.');
    }

    public function testAHandOverTheLedgerRefusesStartsTheFailureBackOffAndFailsTheTick(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 3, $this->clock->now());

        try {
            $this->failedHeads($this->refusingLedger())->backOff('alpha', $head, new RuntimeException('down'));
            self::fail('The refused hand-over was swallowed.');
        } catch (WatcherEventNotRecorded) {
            // Expected: the tick fails, so the hand-over is tried again.
        }

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
        self::assertSame(3, $this->pending->failuresOf('alpha', $head));
        self::assertLoggedError('error', 'The install-wide failure back-off started because a hand-over failed.');
    }

    public function testAFailureLineTheLedgerRefusesBeforeTheHandOverStartsNoFailureBackOff(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 2, $this->clock->now());

        try {
            $this->failedHeads($this->refusingLedger())->backOff('alpha', $head, new RuntimeException('down'));
            self::fail('The refused failure line was swallowed.');
        } catch (WatcherEventNotRecorded) {
            // Expected: the tick fails, so the line is tried again.
        }

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAHandOverFailureIsRethrownAndTheFailedBackOffLoggedWhenTheBackOffCannotStartEither(): void
    {
        [$head] = $this->twoQueuedHeads();
        $this->pending->backOff(new HeadFailure('alpha', $head, 'RuntimeException: down'), 3, $this->clock->now());
        $installWide = self::createStub(InstallWideFailures::class);
        $installWide->method('handOverFailed')->willThrowException(new RuntimeException('budget_shared_hold is locked'));
        $logger = new WatcherRecordingLogger();

        try {
            $this->failedHeadsWith($this->refusingLedger(), $installWide, $logger)->backOff('alpha', $head, new RuntimeException('down'));
            self::fail('The refused hand-over was swallowed.');
        } catch (WatcherEventNotRecorded) {
            // Expected, because the hand-over's own failure, not the back-off's, must fail the tick.
        }

        $notStarted = array_find($logger->logged, static fn (array $line): bool => 'The failed hand-over could not start the install-wide failure back-off.' === $line[0]);
        self::assertIsArray($notStarted);
        $exception = $notStarted[1]['exception'] ?? null;
        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertSame('budget_shared_hold is locked', $exception->getMessage());
    }

    public function testAnInstallWideRecordWhoseFlushFailsLeavesTheEntityManagerOpenForTheNextHead(): void
    {
        [$first, $next] = $this->twoQueuedHeads();
        // A unique item and an earlier row of each head under another error, because that refuses only the real flush, on every engine, as a locked Budget table would, and closes the entity manager every holder shares.
        foreach ([$first, $next] as $head) {
            $this->entities->persist(new ItemFailureRecord(json_encode(['watcher head', 'alpha', $head->id->value], JSON_THROW_ON_ERROR), 'earlier error', $this->clock->now()));
        }
        $this->entities->flush();
        $this->entities->clear();
        $this->entities->getConnection()->executeStatement('CREATE UNIQUE INDEX refuse_item_failure ON budget_item_failure (item)');
        $failed = $this->failedHeads(new DashboardLedger());

        $failed->backOff('alpha', $first, new RuntimeException('CI endpoint down'));
        $failed->backOff('alpha', $next, new RuntimeException('CI endpoint down'));

        self::assertTrue($this->entities->isOpen());
        self::assertSame(1, $this->pending->failuresOf('alpha', $first));
        self::assertSame(1, $this->pending->failuresOf('alpha', $next));
        self::assertLoggedErrors(2, 'The install-wide failure record failed; the head still backs off alone.');
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-11-04T10:00:00+00:00');
        $this->entities = $entities;
        $this->pending = new PendingHeads($entities, $this->clock);
        $this->holds = new DoctrineHolds($entities, $this->clock);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::HELD_NAME]);
        parent::tearDown();
    }

    /**
     * @return array{OpenChange, OpenChange}
     */
    private function twoQueuedHeads(): array
    {
        $heads = [RecordedForge::change('7', 'a', '2026-11-04T09:00:00Z'), RecordedForge::change('8', 'b', '2026-11-04T09:00:00Z')];
        $this->pending->enqueue('alpha', $heads);

        return $heads;
    }

    // Wrapped twice, as a step's failure around a mirror update's failure around the hold, so only a walk along the chain finds it.
    private function diskHold(): RuntimeException
    {
        $held = new NewWorkHeld(new DiskHold(DiskFloor::Bytes, 'var/mirrors', 999, 1000));

        return new RuntimeException('the build checkout failed', 0, new RuntimeException('the mirror was not updated: '.$held->getMessage(), 0, $held));
    }

    /**
     * @return list<string>
     */
    private function dueAfter(int $seconds): array
    {
        $this->clock->sleep($seconds);

        return array_map(static fn (OpenChange $due): string => $due->id->value, $this->pending->dueFor('alpha'));
    }

    private function startedRoundOf(OpenChange $head): void
    {
        $this->entities->persist(new StartedRound('alpha', $head, 'round-1'));
        $this->entities->flush();
        $this->entities->clear();
    }

    /**
     * @return list<bool>
     */
    private function roundsEnded(): array
    {
        return array_map(static fn (mixed $ended): bool => (bool) $ended, $this->entities->getConnection()->fetchFirstColumn('SELECT round_ended FROM watcher_started_round'));
    }

    private function refusingLedger(): Ledger
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::failed('the ledger is read-only'));

        return $ledger;
    }

    private function failedHeads(Ledger $ledger): FailedHeads
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $logger = new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No log records.'));
        $installWide = new DoctrineInstallWideFailures($this->entities, $doctrine, $this->holds, $this->clock, $logger);

        return $this->failedHeadsWith($ledger, $installWide, $logger);
    }

    // The container's redactor, so the test proves the wiring: the names config/services.yaml holds, behind the Platform contract.
    private function failedHeadsWith(Ledger $ledger, InstallWideFailures $installWide, LoggerInterface $logger): FailedHeads
    {
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);

        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);

        return new FailedHeads($this->pending, new WatcherLedger($ledger), $this->clock, $redactor, $this->entities->getConnection(), $installWide, $logger, $doctrine, new ReviewSlots($this->entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()));
    }
}
