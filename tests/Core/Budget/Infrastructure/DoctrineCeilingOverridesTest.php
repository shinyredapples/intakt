<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\CeilingOverrideExpiredDuringWrite;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineCeilingOverrides::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideAccountTooLong::class)]
#[CoversClass(CeilingOverrideExpiredDuringWrite::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(ActiveCeilingOverrides::class)]
#[UsesClass(Account::class)]
#[UsesClass(UsageWindow::class)]
final class DoctrineCeilingOverridesTest extends KernelTestCase
{
    private const string NOW = '+0 seconds';
    private const string FOR_A_DAY = '+1 day';

    private MockClock $clock;
    private EntityManagerInterface $entities;
    private DoctrineCeilingOverrides $overrides;

    public function testTheLatestActivePlacementOfEachWindowIsTheOverrideOfTheAccount(): void
    {
        $this->place(
            $this->main(UsageWindow::FiveHour, 95.0, ['-2 hours', self::FOR_A_DAY]),
            $this->main(UsageWindow::FiveHour, 80.0, ['-1 hour', self::FOR_A_DAY]),
            $this->main(UsageWindow::Weekly, 70.0, ['-1 hour', self::FOR_A_DAY]),
        );

        self::assertSame(['five-hour' => 80.0, 'weekly' => 70.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testAnAccountWithoutPlacementsHasNoOverride(): void
    {
        self::assertSame([], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testOnlyTheOverridesOfThatProviderAndAccountNameCount(): void
    {
        $this->place(
            $this->ofAccount($this->claude('spare'), UsageWindow::FiveHour, 95.0),
            $this->ofAccount(new Account(Provider::Codex, 'main'), UsageWindow::Weekly, 60.0),
            $this->main(UsageWindow::Weekly, 70.0, ['-1 hour', self::FOR_A_DAY]),
        );

        self::assertSame(['weekly' => 70.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testAnOverrideEndsAtItsExpiryAndNotASecondBefore(): void
    {
        $this->place($this->main(UsageWindow::FiveHour, 95.0, ['-1 hour', '+1 hour']));

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), '+3599 seconds'));
        self::assertSame([], $this->activeFor($this->claude('main'), '+1 hour'));
    }

    public function testAnOverrideAppliesFromItsPlacementAndNotASecondBefore(): void
    {
        $this->place($this->main(UsageWindow::FiveHour, 95.0, ['+1 hour', self::FOR_A_DAY]));

        self::assertSame([], $this->activeFor($this->claude('main'), '+3599 seconds'));
        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), '+1 hour'));
    }

    public function testAtTheExpiryOfTheNewerPlacementTheOlderOneStillActiveIsTheOverride(): void
    {
        $this->place(
            $this->main(UsageWindow::FiveHour, 95.0, ['-2 hours', self::FOR_A_DAY]),
            $this->main(UsageWindow::FiveHour, 80.0, ['-1 hour', '+1 hour']),
        );

        self::assertSame(['five-hour' => 80.0], $this->activeFor($this->claude('main'), '+3599 seconds'));
        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), '+1 hour'));
    }

    public function testOneReadKnowsTheOlderPlacementThatTakesOverAtTheNewerOnesExpiryAndTheConfiguredCeilingAfterIt(): void
    {
        $this->place(
            $this->main(UsageWindow::FiveHour, 95.0, ['-2 hours', '+2 hours']),
            $this->main(UsageWindow::FiveHour, 80.0, ['-1 hour', '+1 hour']),
        );
        $this->entities->clear();

        $read = $this->overrides->activeFor($this->claude('main'), $this->at(self::NOW));
        $configured = ['five-hour' => 90.0, 'weekly' => 90.0];

        self::assertSame(
            [['five-hour' => 80.0, 'weekly' => 90.0], ['five-hour' => 95.0, 'weekly' => 90.0], ['five-hour' => 90.0, 'weekly' => 90.0]],
            [$read->under($configured, $this->at('+3599 seconds')), $read->under($configured, $this->at('+1 hour')), $read->under($configured, $this->at('+2 hours'))],
        );
        self::assertEquals([$this->at('+1 hour'), $this->at('+2 hours')], $read->expiries());
    }

    public function testOfTwoPlacementsInTheSameSecondTheOneStoredLastIsTheOverride(): void
    {
        $this->place(
            $this->main(UsageWindow::FiveHour, 80.0, ['-1 hour', self::FOR_A_DAY]),
            $this->main(UsageWindow::FiveHour, 95.0, ['-1 hour', self::FOR_A_DAY]),
        );

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testThePlacementAndItsExpiryAreStoredInUtc(): void
    {
        $this->place(new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 95.0, new DateTimeImmutable('2026-12-09T10:00:00+02:00'), new DateTimeImmutable('2026-12-08T10:00:00+02:00')));

        $stored = $this->entities->getConnection()->fetchAssociative('SELECT until, placed_at FROM budget_ceiling_override');

        self::assertSame(['until' => '2026-12-09 08:00:00', 'placed_at' => '2026-12-08 08:00:00'], $stored);
    }

    public function testAnAccountNameOfTheColumnLengthIsStored(): void
    {
        $name = 'a'.str_repeat('b', CeilingOverrideRecord::ACCOUNT_LENGTH - 1);
        $this->place($this->ofAccount($this->claude($name), UsageWindow::FiveHour, 95.0));

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude($name), self::NOW));
    }

    public function testAnAccountNameLongerThanTheColumnIsRefusedBeforeAnythingIsStored(): void
    {
        $name = 'a'.str_repeat('b', CeilingOverrideRecord::ACCOUNT_LENGTH);

        try {
            $this->place($this->ofAccount($this->claude($name), UsageWindow::FiveHour, 95.0));
            self::fail('The override was stored.');
        } catch (CeilingOverrideAccountTooLong $refusal) {
            self::assertStringContainsString('255 characters', $refusal->getMessage());
            self::assertSame(0, $this->entities->getRepository(CeilingOverrideRecord::class)->count());
        }
    }

    // Another owner commits a newer override of both windows once the reader's first statement has its rows; a reader that took one window per statement would pair the old five-hour ceiling with the new weekly one.
    public function testAnOverrideCommittedWhileTheOverridesAreReadNeverMixesWithTheOlderOnesOfTheOtherWindow(): void
    {
        $this->place(
            $this->main(UsageWindow::FiveHour, 92.0, ['-2 hours', self::FOR_A_DAY]),
            $this->main(UsageWindow::FiveHour, 95.0, ['-1 hour', self::FOR_A_DAY]),
            $this->main(UsageWindow::Weekly, 85.0, ['-2 hours', self::FOR_A_DAY]),
            $this->main(UsageWindow::Weekly, 88.0, ['-1 hour', self::FOR_A_DAY]),
        );

        $otherOwner = $this->onItsOwnConnection(new Configuration());
        $interleaving = new AnotherOwnerOverridesAfterTheFirstRead(function () use ($otherOwner): void {
            foreach (UsageWindow::cases() as $window) {
                $otherOwner->record($this->main($window, 50.0, ['-1 minute', self::FOR_A_DAY]));
            }
        });
        $reader = $this->onItsOwnConnection(new Configuration()->setMiddlewares([$interleaving]));

        $active = $reader->activeFor($this->claude('main'), $this->clock->now())->under([], $this->clock->now());

        self::assertSame(['five-hour' => 95.0, 'weekly' => 88.0], $active);
        self::assertSame(1, $interleaving->statements);
        self::assertSame(['five-hour' => 50.0, 'weekly' => 50.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testAnOverrideAndTheEndOfTheBudgetBackOffReadBeforeItAreBothVisibleAfterTheCommit(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());
        $this->clock->sleep(60);

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertTrue($ended);
        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), self::NOW));
        self::assertSame([['budget-back-off', '2026-12-08 10:01:00']], $this->storedHolds());
        self::assertSame([], $this->holds()->sharedInEffect());
    }

    // The clock reaches the override's expiry once the end of the back-off is written and before it commits, so the end is rolled back and the override is stored alone.
    public function testAnOverrideThatExpiresDuringTheWriteIsStoredAloneAndTheBudgetBackOffStaysInEffect(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $slow = $this->onItsOwnConnection(new Configuration()->setMiddlewares([new TimePassesAfterTheBudgetBackOffEnd(fn () => $this->clock->sleep(600))]));
        $readBefore = $slow->budgetBackOffPositions($this->clock->now());

        $ended = $slow->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, '+10 minutes']), $readBefore);

        self::assertFalse($ended);
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame([SharedHold::BudgetBackOff], $this->holds()->sharedInEffect());
        self::assertSame([['five-hour', '2026-12-08 10:10:00', '2026-12-08 10:00:00']], $this->storedOverrides());
    }

    public function testAnOverrideStillInForceOneSecondBeforeItsExpiryAfterTheWriteEndsTheBudgetBackOff(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $slow = $this->onItsOwnConnection(new Configuration()->setMiddlewares([new TimePassesAfterTheBudgetBackOffEnd(fn () => $this->clock->sleep(599))]));
        $readBefore = $slow->budgetBackOffPositions($this->clock->now());

        $ended = $slow->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, '+10 minutes']), $readBefore);

        self::assertTrue($ended);
        self::assertSame([['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
        self::assertSame([['five-hour', '2026-12-08 10:10:00', '2026-12-08 10:00:00']], $this->storedOverrides());
    }

    // The override kept from the rolled-back write must not stop the next one, which may get the same position.
    public function testAfterAnOverrideExpiredDuringTheWriteTheNextOverrideIsStoredToo(): void
    {
        $slow = $this->onItsOwnConnection(new Configuration()->setMiddlewares([new TimePassesAfterTheBudgetBackOffEnd(fn () => $this->clock->sleep(600))]));
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));

        $first = $slow->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, '+10 minutes']), $slow->budgetBackOffPositions($this->clock->now()));
        $second = $slow->recordEndingBudgetBackOff($this->main(UsageWindow::Weekly, 80.0, [self::NOW, self::FOR_A_DAY]), $slow->budgetBackOffPositions($this->clock->now()));

        self::assertSame([false, true], [$first, $second]);
        self::assertSame([['five-hour', '2026-12-08 10:10:00', '2026-12-08 10:00:00'], ['weekly', '2026-12-09 10:10:00', '2026-12-08 10:10:00']], $this->storedOverrides());
    }

    public function testAWriteWaitingInTheEntityManagerSurvivesAnOverrideThatExpiresDuringTheWrite(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $entities = $this->ownEntityManager(new Configuration()->setMiddlewares([new TimePassesAfterTheBudgetBackOffEnd(fn () => $this->clock->sleep(600))]));
        $slow = new DoctrineCeilingOverrides($entities, $this->clock);
        $readBefore = $slow->budgetBackOffPositions($this->clock->now());
        $entities->persist(new SharedHoldRecord(SharedHold::FailureBackOff, $this->at('+1 day'), $this->clock->now()));

        $ended = $slow->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, '+10 minutes']), $readBefore);
        $entities->flush();

        self::assertFalse($ended);
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00'], ['failure-back-off', '2026-12-09 10:00:00']], $this->storedHolds());
    }

    public function testAFailedEndOfTheBudgetBackOffRollsTheOverrideBackAndLeavesTheBackOffInEffect(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $failing = $this->onItsOwnConnection(new Configuration()->setMiddlewares([new FirstBudgetBackOffEndFails()]));
        $readBefore = $failing->budgetBackOffPositions($this->clock->now());

        try {
            $_ = $failing->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);
            self::fail('The override was recorded.');
        } catch (RuntimeException $failure) {
            self::assertSame(FirstBudgetBackOffEndFails::FAILURE, $failure->getMessage());
        }

        self::assertSame(0, $this->entities->getRepository(CeilingOverrideRecord::class)->count());
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame([SharedHold::BudgetBackOff], $this->holds()->sharedInEffect());
    }

    public function testAnOverrideKeepsACrashBackOffInEffectWhileItEndsTheBudgetBackOff(): void
    {
        $this->holds()->hold(SharedHold::FailureBackOff, $this->at('+15 minutes'));
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertTrue($ended);
        self::assertSame([['failure-back-off', '2026-12-08 10:15:00'], ['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
        self::assertSame([SharedHold::FailureBackOff], $this->holds()->sharedInEffect());
    }

    // Another worker commits a budget back-off in the same second once the owner's position was read; it rests on a reading the owner's decision never saw, so it stays.
    public function testABudgetBackOffPlacedAfterThePositionWasReadStaysInEffect(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+1 hour'));
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());
        $otherWorker = new DoctrineHolds($this->ownEntityManager(new Configuration()), $this->clock);
        $otherWorker->hold(SharedHold::BudgetBackOff, $this->at('+2 hours'));

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertTrue($ended);
        self::assertSame([['budget-back-off', '2026-12-08 10:00:00'], ['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame([SharedHold::BudgetBackOff], $this->holds()->sharedInEffect());
    }

    // A database hands out a position at insert, not at commit: the back-off with the lower position commits after the owner's read, so a maximum would have ended it.
    public function testABudgetBackOffWithALowerPositionThatCommitsAfterTheReadStaysInEffect(): void
    {
        $connection = $this->entities->getConnection();
        $insert = 'INSERT INTO budget_shared_hold (position, hold, until, placed_at) VALUES (?, ?, ?, ?)';
        $connection->executeStatement($insert, [11, 'budget-back-off', '2026-12-08 11:00:00', '2026-12-08 10:00:00']);
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());
        $connection->executeStatement($insert, [10, 'budget-back-off', '2026-12-08 12:00:00', '2026-12-08 10:00:00']);

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertTrue($ended);
        self::assertSame([11], $readBefore);
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00'], ['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
    }

    public function testABudgetBackOffThatEndsBeforeThePlacementKeepsItsOwnEnd(): void
    {
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+1 minute'));
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());
        $this->clock->sleep(120);

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertFalse($ended);
        self::assertSame([['budget-back-off', '2026-12-08 10:01:00']], $this->storedHolds());
    }

    public function testWithoutABudgetBackOffThePositionIsZeroAndTheOverrideIsStillRecorded(): void
    {
        $readBefore = $this->overrides->budgetBackOffPositions($this->clock->now());
        $this->holds()->hold(SharedHold::BudgetBackOff, $this->at('+1 hour'));

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::Weekly, 95.0, [self::NOW, self::FOR_A_DAY]), $readBefore);

        self::assertFalse($ended);
        self::assertSame([], $readBefore);
        self::assertSame(['weekly' => 95.0], $this->activeFor($this->claude('main'), self::NOW));
        self::assertSame([SharedHold::BudgetBackOff], $this->holds()->sharedInEffect());
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-08T10:00:00Z');
        $this->overrides = new DoctrineCeilingOverrides($entities, $this->clock);
    }

    /**
     * @param array{string, string} $placedAndUntil
     */
    private function main(UsageWindow $window, float $ceiling, array $placedAndUntil): CeilingOverrideRecord
    {
        [$placedAt, $until] = $placedAndUntil;

        return new CeilingOverrideRecord($this->claude('main'), $window, $ceiling, $this->at($until), $this->at($placedAt));
    }

    private function place(CeilingOverrideRecord ...$overrides): void
    {
        foreach ($overrides as $override) {
            $this->overrides->record($override);
        }

        $this->entities->clear();
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    /**
     * @return array<string, float>
     */
    private function activeFor(Account $account, string $shift): array
    {
        $this->entities->clear();

        return $this->overrides->activeFor($account, $this->at($shift))->under([], $this->at($shift));
    }

    private function at(string $shift): DateTimeImmutable
    {
        return $this->clock->now()->modify($shift);
    }

    private function ofAccount(Account $account, UsageWindow $window, float $ceiling): CeilingOverrideRecord
    {
        return new CeilingOverrideRecord($account, $window, $ceiling, $this->at(self::FOR_A_DAY), $this->at('-1 hour'));
    }

    // Its own connection and entity manager, because the owner's command runs in a process of its own.
    private function onItsOwnConnection(Configuration $configuration): DoctrineCeilingOverrides
    {
        return new DoctrineCeilingOverrides($this->ownEntityManager($configuration), $this->clock);
    }

    private function ownEntityManager(Configuration $configuration): EntityManager
    {
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), $configuration);

        return new EntityManager($connection, $this->entities->getConfiguration());
    }

    private function holds(): DoctrineHolds
    {
        return new DoctrineHolds($this->entities, $this->clock);
    }

    /**
     * @return list<list<mixed>>
     */
    private function storedHolds(): array
    {
        return $this->entities->getConnection()->fetchAllNumeric('SELECT hold, until FROM budget_shared_hold ORDER BY position');
    }

    /**
     * @return list<list<mixed>>
     */
    private function storedOverrides(): array
    {
        return $this->entities->getConnection()->fetchAllNumeric('SELECT usage_window, until, placed_at FROM budget_ceiling_override ORDER BY position');
    }
}
