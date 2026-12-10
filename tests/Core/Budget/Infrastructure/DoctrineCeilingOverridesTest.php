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
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineCeilingOverrides::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideAccountTooLong::class)]
#[CoversClass(SharedHoldRecord::class)]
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

    // A worker places a budget back-off after the owner's command decided the override frees the account and before the release; that hold is a newer decision and must stay.
    public function testABudgetBackOffPlacedBetweenTheDecisionAndTheReleaseIsNotEnded(): void
    {
        $decided = new SharedHoldRecord(SharedHold::BudgetBackOff, $this->at('+1 hour'), $this->at('-1 hour'));
        $this->entities->persist($decided);
        $this->entities->flush();
        $upTo = $this->overrides->budgetBackOffsInEffect($this->at(self::NOW));

        $later = new SharedHoldRecord(SharedHold::BudgetBackOff, $this->at('+2 hours'), $this->at(self::NOW));
        $this->entities->persist($later);
        $this->entities->flush();

        $ended = $this->overrides->recordEndingBudgetBackOff($this->main(UsageWindow::FiveHour, 95.0, [self::NOW, self::FOR_A_DAY]), $upTo);

        self::assertSame(1, $ended);
        $this->entities->clear();
        $untils = array_map(static fn (SharedHoldRecord $hold): int => $hold->until->getTimestamp(), $this->entities->getRepository(SharedHoldRecord::class)->findBy([], ['position' => 'ASC']));
        self::assertSame([$this->at(self::NOW)->getTimestamp(), $this->at('+2 hours')->getTimestamp()], $untils);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-08T10:00:00Z');
        $this->overrides = new DoctrineCeilingOverrides($entities);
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
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), $configuration);

        return new DoctrineCeilingOverrides(new EntityManager($connection, $this->entities->getConfiguration()));
    }
}
