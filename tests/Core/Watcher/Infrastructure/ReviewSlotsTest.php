<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Watcher\Domain\NoFreeReviewSlot;
use Intakt\Core\Watcher\Domain\ReviewSlotsMustBePositive;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(ReviewSlots::class)]
#[CoversClass(ReviewSlotsMustBePositive::class)]
#[CoversClass(NoFreeReviewSlot::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(ReviewAdmissionUnknown::class)]
final class ReviewSlotsTest extends KernelTestCase
{
    private EntityManagerInterface $entities;

    private LockFactory $locks;

    private StalledRounds $stalls;

    private DeployAdmission $deploy;

    public function testTheReviewSlotsFollowTheBuildSlotsWhenTheInstallLeavesThemOut(): void
    {
        $container = self::getContainer();

        self::assertSame($container->getParameter(BuildServices::SLOTS), $container->getParameter(LanesServices::REVIEW_SLOTS));
    }

    #[DataProvider('slotCountsBelowOne')]
    public function testAReviewSlotCountBelowOneIsRefused(int $slots): void
    {
        $this->expectExceptionObject(ReviewSlotsMustBePositive::given($slots));

        new ReviewSlots($this->entities, $this->locks, $slots, $this->stalls, $this->deploy);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function slotCountsBelowOne(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    public function testOneReviewSlotIsAllowedAndFreeWhileNoRoundRuns(): void
    {
        self::assertSame(1, $this->slots(1)->free());
    }

    public function testARunningRoundHoldsASlotAndAStaleOrEndedOneDoesNot(): void
    {
        $this->started('7', 'a', 'round-running');
        $this->started('8', 'b', 'round-stale');
        $this->started('9', 'c', 'round-judged');
        $this->entities->getConnection()->executeStatement("UPDATE watcher_started_round SET stale = ? WHERE round_id = 'round-stale'", [true], ['boolean']);
        $this->slots(3)->ended('round-judged');

        self::assertSame(2, $this->slots(3)->free());
    }

    public function testARoundPastItsWaitCeilingIsEndedAtTheCountAndARoundInTimeKeepsItsSlot(): void
    {
        $this->started('7', 'a', 'round-stalled');
        $this->started('8', 'b', 'round-in-time');
        $this->stalls->stall('round-stalled');

        $free = $this->slots(2)->free();

        self::assertSame([1, ['round-in-time'], ['round-stalled']], [$free, $this->holding(), $this->endedRounds()]);
    }

    public function testAStallWhoseEndCannotBeWrittenKeepsItsSlotAndTheCountFails(): void
    {
        $this->started('7', 'a', 'round-stalled');
        $this->stalls->stall('round-stalled');
        $connection = $this->entities->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that refuses the end is written in SQLite.');
        }
        $connection->executeStatement("CREATE TRIGGER refuse_end BEFORE UPDATE ON watcher_started_round BEGIN SELECT RAISE(ABORT, 'end refused'); END");
        $refused = null;

        try {
            $this->slots(1)->free();
        } catch (DriverException $failure) {
            $refused = $failure;
        } finally {
            $connection->executeStatement('DROP TRIGGER refuse_end');
        }

        self::assertSame([true, ['round-stalled']], [$refused instanceof DriverException, $this->holding()]);
    }

    public function testTheEndOfAnEarlierRoundOfTheSameHeadLeavesTheNewerRoundHoldingItsSlot(): void
    {
        $this->started('7', 'a', 'round-newer');

        $this->slots(1)->ended('round-earlier');

        self::assertSame(0, $this->slots(1)->free());
    }

    public function testMoreRoundsThanSlotsLeaveNoSlotFreeRatherThanANegativeCount(): void
    {
        $this->started('7', 'a', 'round-1');
        $this->started('8', 'b', 'round-2');

        self::assertSame(0, $this->slots(1)->free());
    }

    public function testAStartWithEverySlotHeldIsRefusedAndRunsNothing(): void
    {
        $this->started('7', 'a', 'round-1');
        $ran = false;

        try {
            $this->slots(1)->startInAFreeSlot(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A start past the last slot ran.');
        } catch (NoFreeReviewSlot $full) {
            self::assertSame([false, 'Every one of the 1 review slots holds a round, so no round starts now.'], [$ran, $full->getMessage()]);
        }
    }

    public function testAStartWhileAnotherStartCountsTheSlotsIsRefusedAndRunsNothing(): void
    {
        $other = $this->locks->createLock(ReviewSlots::START_LOCK);
        self::assertTrue($other->acquire(false));
        $ran = false;

        try {
            $this->slots(1)->startInAFreeSlot(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A start ran while another start counted the slots.');
        } catch (NoFreeReviewSlot) {
            self::assertFalse($ran);
        } finally {
            $other->release();
        }
    }

    public function testAStartWhileADeployHoldsReviewAdmissionClosedIsRefusedRunsNothingAndFreesTheLock(): void
    {
        $this->deploy->close();
        $ran = false;

        try {
            $this->slots(2)->startInAFreeSlot(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A start ran while a deploy held review admission closed.');
        } catch (NoFreeReviewSlot $held) {
            self::assertSame([false, 'A deploy found the install idle and holds new review rounds back until its drain is lifted, so no round starts now.'], [$ran, $held->getMessage()]);
        }

        self::assertTrue($this->locks->createLock(ReviewSlots::START_LOCK)->acquire(false));
    }

    public function testAStartThatCannotReadTheDeploysMarkWaitsWithTheReasonInsteadOfFailingItsHead(): void
    {
        $this->deploy->becomeUnreadable(new ReviewAdmissionUnknown('The deploy\'s review admission mark cannot be read (it is not a regular file).'));
        $ran = false;

        try {
            $this->slots(2)->startInAFreeSlot(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A start ran while the deploy\'s mark could not be read.');
        } catch (NoFreeReviewSlot $held) {
            self::assertFalse($ran);
            self::assertStringContainsString('cannot be read, so no round starts now: The deploy\'s review admission mark cannot be read (it is not a regular file).', $held->getMessage());
        }

        self::assertTrue($this->locks->createLock(ReviewSlots::START_LOCK)->acquire(false));
    }

    public function testAStartInAFreeSlotRunsAndReleasesTheLockForTheNextStart(): void
    {
        $runs = 0;
        $slots = $this->slots(2);

        $slots->startInAFreeSlot(static function () use (&$runs): void {
            ++$runs;
        });
        $slots->startInAFreeSlot(static function () use (&$runs): void {
            ++$runs;
        });

        self::assertSame(2, $runs);
    }

    public function testAStartInAFreeSlotHandsItsRoundStartHoldOnToTheStartsNestedInIt(): void
    {
        $handedOn = null;

        $this->slots(1)->startInAFreeSlot(function () use (&$handedOn): void {
            $handedOn = $this->deploy->holdHandedOn();
        });

        self::assertTrue($handedOn);
    }

    public function testAListingThatNoLongerNamesAPullRequestEndsOnlyThatProjectsRoundOfIt(): void
    {
        $this->started('7', 'a', 'round-closed');
        $this->started('8', 'b', 'round-open');
        $this->startedIn('beta', $this->head('7', 'a'), 'round-other-project');

        $this->slots(3)->endClosed('alpha', [new ChangeId('8')]);

        self::assertSame(['round-open', 'round-other-project'], $this->holding());
    }

    public function testAHandOverEndsTheRoundOfExactlyThatHead(): void
    {
        $this->started('7', 'a', 'round-handed-over');
        $this->started('8', 'b', 'round-other-head');

        $this->slots(2)->endHandedOver('alpha', $this->head('7', 'a'));
        $this->slots(2)->endHandedOver('alpha', $this->head('8', 'c'));

        self::assertSame(['round-other-head'], $this->holding());
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->stalls = new StalledRounds();
        $this->deploy = new DeployAdmission();
    }

    private function slots(int $slots): ReviewSlots
    {
        return new ReviewSlots($this->entities, $this->locks, $slots, $this->stalls, $this->deploy);
    }

    private function started(string $change, string $head, string $roundId): void
    {
        $this->startedIn('alpha', $this->head($change, $head), $roundId);
    }

    private function head(string $change, string $head): OpenChange
    {
        return RecordedForge::change($change, $head, '2026-11-02T09:00:00Z');
    }

    private function startedIn(string $project, OpenChange $head, string $roundId): void
    {
        $this->entities->persist(new StartedRound($project, $head, $roundId));
        $this->entities->flush();
        $this->entities->clear();
    }

    /**
     * @return list<string>
     */
    private function holding(): array
    {
        /** @var list<string> $rounds */
        $rounds = $this->entities->getConnection()->fetchFirstColumn('SELECT round_id FROM watcher_started_round WHERE round_ended = ? ORDER BY round_id', [false], ['boolean']);

        return $rounds;
    }

    /**
     * @return list<string>
     */
    private function endedRounds(): array
    {
        /** @var list<string> $rounds */
        $rounds = $this->entities->getConnection()->fetchFirstColumn('SELECT round_id FROM watcher_started_round WHERE round_ended = ? ORDER BY round_id', [true], ['boolean']);

        return $rounds;
    }
}
