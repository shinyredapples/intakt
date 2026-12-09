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
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(DoctrineCeilingOverrides::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideAccountTooLong::class)]
#[UsesClass(Account::class)]
#[UsesClass(UsageWindow::class)]
final class DoctrineCeilingOverridesTest extends KernelTestCase
{
    private const string NOW = '2026-12-08T10:00:00Z';

    private EntityManagerInterface $entities;
    private DoctrineCeilingOverrides $overrides;

    public function testTheLatestActivePlacementOfEachWindowIsTheOverrideOfTheAccount(): void
    {
        $this->place($this->claude('main'), UsageWindow::FiveHour, 95.0, '+1 day', '-2 hours');
        $this->place($this->claude('main'), UsageWindow::FiveHour, 80.0, '+1 day', '-1 hour');
        $this->place($this->claude('main'), UsageWindow::Weekly, 70.0, '+1 day', '-1 hour');

        self::assertSame(['five-hour' => 80.0, 'weekly' => 70.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testAnAccountWithoutPlacementsHasNoOverride(): void
    {
        self::assertSame([], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testOnlyTheOverridesOfThatProviderAndAccountNameCount(): void
    {
        $this->place($this->claude('spare'), UsageWindow::FiveHour, 95.0, '+1 day', '-1 hour');
        $this->place(new Account(Provider::Codex, 'main'), UsageWindow::Weekly, 60.0, '+1 day', '-1 hour');
        $this->place($this->claude('main'), UsageWindow::Weekly, 70.0, '+1 day', '-1 hour');

        self::assertSame(['weekly' => 70.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testAnOverrideEndsAtItsExpiryAndNotASecondBefore(): void
    {
        $this->place($this->claude('main'), UsageWindow::FiveHour, 95.0, '+1 hour', '-1 hour');

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), '2026-12-08T10:59:59Z'));
        self::assertSame([], $this->activeFor($this->claude('main'), '2026-12-08T11:00:00Z'));
    }

    public function testAtTheExpiryOfTheNewerPlacementTheOlderOneStillActiveIsTheOverride(): void
    {
        $this->place($this->claude('main'), UsageWindow::FiveHour, 95.0, '+1 day', '-2 hours');
        $this->place($this->claude('main'), UsageWindow::FiveHour, 80.0, '+1 hour', '-1 hour');

        self::assertSame(['five-hour' => 80.0], $this->activeFor($this->claude('main'), '2026-12-08T10:59:59Z'));
        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), '2026-12-08T11:00:00Z'));
    }

    public function testOfTwoPlacementsInTheSameSecondTheOneStoredLastIsTheOverride(): void
    {
        $this->place($this->claude('main'), UsageWindow::FiveHour, 80.0, '+1 day', '-1 hour');
        $this->place($this->claude('main'), UsageWindow::FiveHour, 95.0, '+1 day', '-1 hour');

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    public function testThePlacementAndItsExpiryAreStoredInUtc(): void
    {
        $this->overrides->record(new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 95.0, new DateTimeImmutable('2026-12-09T10:00:00+02:00'), new DateTimeImmutable('2026-12-08T10:00:00+02:00')));
        $this->entities->clear();

        $stored = $this->entities->getConnection()->fetchAssociative('SELECT until, placed_at FROM budget_ceiling_override');

        self::assertSame(['until' => '2026-12-09 08:00:00', 'placed_at' => '2026-12-08 08:00:00'], $stored);
    }

    public function testAnAccountNameOfTheColumnLengthIsStored(): void
    {
        $name = 'a'.str_repeat('b', CeilingOverrideRecord::ACCOUNT_LENGTH - 1);
        $this->place($this->claude($name), UsageWindow::FiveHour, 95.0, '+1 day', '-1 hour');

        self::assertSame(['five-hour' => 95.0], $this->activeFor($this->claude($name), self::NOW));
    }

    public function testAnAccountNameLongerThanTheColumnIsRefusedBeforeAnythingIsStored(): void
    {
        $name = 'a'.str_repeat('b', CeilingOverrideRecord::ACCOUNT_LENGTH);

        try {
            $this->place($this->claude($name), UsageWindow::FiveHour, 95.0, '+1 day', '-1 hour');
            self::fail('The override was stored.');
        } catch (CeilingOverrideAccountTooLong $refusal) {
            self::assertStringContainsString('255 characters', $refusal->getMessage());
            self::assertSame(0, $this->entities->getRepository(CeilingOverrideRecord::class)->count());
        }
    }

    // Another owner commits a newer override of both windows once the reader's first statement has its rows; a reader that took one window per statement would pair the old five-hour ceiling with the new weekly one.
    public function testAnOverrideCommittedWhileTheOverridesAreReadNeverMixesWithTheOlderOnesOfTheOtherWindow(): void
    {
        $this->place($this->claude('main'), UsageWindow::FiveHour, 92.0, '+1 day', '-2 hours');
        $this->place($this->claude('main'), UsageWindow::FiveHour, 95.0, '+1 day', '-1 hour');
        $this->place($this->claude('main'), UsageWindow::Weekly, 85.0, '+1 day', '-2 hours');
        $this->place($this->claude('main'), UsageWindow::Weekly, 88.0, '+1 day', '-1 hour');

        $otherOwner = $this->onItsOwnConnection(new Configuration());
        $interleaving = new AnotherOwnerOverridesAfterTheFirstRead(function () use ($otherOwner): void {
            foreach ([UsageWindow::FiveHour, UsageWindow::Weekly] as $window) {
                $otherOwner->record(new CeilingOverrideRecord($this->claude('main'), $window, 50.0, $this->at('+1 day'), $this->at('-1 minute')));
            }
        });
        $reader = $this->onItsOwnConnection(new Configuration()->setMiddlewares([$interleaving]));

        $active = $reader->activeFor($this->claude('main'), $this->at('+0 seconds'));

        self::assertSame(['five-hour' => 95.0, 'weekly' => 88.0], $active);
        self::assertSame(1, $interleaving->statements);
        self::assertSame(['five-hour' => 50.0, 'weekly' => 50.0], $this->activeFor($this->claude('main'), self::NOW));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->overrides = new DoctrineCeilingOverrides($entities);
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function place(Account $account, UsageWindow $window, float $ceiling, string $until, string $placedAt): void
    {
        $this->overrides->record(new CeilingOverrideRecord($account, $window, $ceiling, $this->at($until), $this->at($placedAt)));
    }

    private function at(string $shift): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW)->modify($shift);
    }

    /**
     * @return array<string, float>
     */
    private function activeFor(Account $account, string $at): array
    {
        $this->entities->clear();

        return $this->overrides->activeFor($account, new DateTimeImmutable($at));
    }

    // Its own connection and entity manager, because the owner's command runs in a process of its own.
    private function onItsOwnConnection(Configuration $configuration): DoctrineCeilingOverrides
    {
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), $configuration);

        return new DoctrineCeilingOverrides(new EntityManager($connection, $this->entities->getConfiguration()));
    }
}
