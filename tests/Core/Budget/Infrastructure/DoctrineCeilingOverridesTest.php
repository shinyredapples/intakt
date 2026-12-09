<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeiling;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineCeilingOverrides::class)]
#[CoversClass(ActiveCeiling::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideRefused::class)]
#[UsesClass(Account::class)]
#[UsesClass(UsageWindow::class)]
final class DoctrineCeilingOverridesTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private MockClock $clock;
    private DoctrineCeilingOverrides $overrides;

    public function testASavedOverrideIsScopedToItsProviderAccountAndWindow(): void
    {
        $this->place(UsageWindow::Weekly, 95.0, '+1 hour');
        $this->entities->clear();

        self::assertSame(['weekly' => 95.0], $this->ceilingsOf($this->claude('main')));
        self::assertSame([], $this->ceilingsOf($this->claude('spare')));
        self::assertSame([], $this->ceilingsOf(new Account(Provider::Codex, 'main')));
    }

    public function testAnOverrideEndsAtItsExactExpiry(): void
    {
        $this->place(UsageWindow::FiveHour, 50.0, '+10 minutes');

        $this->clock->sleep(599);
        self::assertSame(['five-hour' => 50.0], $this->ceilingsOf($this->claude('main')));
        $this->clock->sleep(1);
        self::assertSame([], $this->ceilingsOf($this->claude('main')));
    }

    public function testAShorterReplacementFallsBackToConfigurationWhileTheLongerOverrideWouldStillBeActive(): void
    {
        $this->place(UsageWindow::FiveHour, 95.0, '+2 hours');
        $this->place(UsageWindow::FiveHour, 40.0, '+10 minutes');

        self::assertSame(['five-hour' => 40.0], $this->ceilingsOf($this->claude('main')));
        $this->clock->sleep(600);
        self::assertSame([], $this->ceilingsOf($this->claude('main')));
    }

    public function testTheTwoWindowsOfOneAccountKeepTheirOwnOverrides(): void
    {
        $this->place(UsageWindow::FiveHour, 95.0, '+1 hour');
        $this->place(UsageWindow::Weekly, 70.0, '+1 hour');

        self::assertSame(['five-hour' => 95.0, 'weekly' => 70.0], $this->ceilingsOf($this->claude('main')));
    }

    public function testAnActiveOverrideCarriesItsExpiry(): void
    {
        $this->place(UsageWindow::Weekly, 70.0, '+1 hour');
        $this->entities->clear();

        self::assertEquals(new DateTimeImmutable('2026-12-08T09:00:00Z'), $this->overrides->activeFor($this->claude('main'), $this->clock->now())['weekly']->until);
    }

    public function testBothWindowsAreJudgedAtTheMomentTheCallerGives(): void
    {
        $expiry = $this->clock->now()->modify('+1 minute');
        $this->overrides->place(new CeilingOverrideRecord($this->claude('main'), UsageWindow::FiveHour, 50.0, $expiry));
        $this->overrides->place(new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 60.0, $expiry));

        self::assertCount(2, $this->overrides->activeFor($this->claude('main'), $expiry->modify('-1 second')));
        self::assertSame([], $this->overrides->activeFor($this->claude('main'), $expiry));
    }

    public function testEveryWindowIsReadFromTheNewestWholePlacementWhileOthersAreWritten(): void
    {
        $this->place(UsageWindow::FiveHour, 95.0, '+1 hour');
        $this->place(UsageWindow::Weekly, 70.0, '+1 hour');
        $writer = $this->overrides;
        $account = $this->claude('main');
        $placements = [[40.0, 30.0], [20.0, 10.0]];
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        $interleaved = new class($this->entities, static function () use ($writer, $account, &$placements, $queries): void {
            [$fiveHour, $weekly] = array_shift($placements) ?? [1.0, 1.0];
            $writer->place(new CeilingOverrideRecord($account, UsageWindow::FiveHour, $fiveHour, new DateTimeImmutable('2026-12-08T09:00:00Z')));
            $writer->place(new CeilingOverrideRecord($account, UsageWindow::Weekly, $weekly, new DateTimeImmutable('2026-12-08T09:00:00Z')));
            // Reset after the writes, because only the read's own statements may count, not the other process's writes.
            $queries->reset();
        }) extends EntityManagerDecorator {
            public function __construct(EntityManagerInterface $wrapped, private readonly Closure $write)
            {
                parent::__construct($wrapped);
            }

            #[Override]
            public function createQueryBuilder(): QueryBuilder
            {
                $query = parent::createQueryBuilder();
                ($this->write)();

                return $query;
            }

            #[Override]
            public function createQuery(string $dql = ''): Query
            {
                $query = parent::createQuery($dql);
                ($this->write)();

                return $query;
            }
        };

        $ceilings = array_map(static fn (ActiveCeiling $ceiling): float => $ceiling->ceiling, new DoctrineCeilingOverrides($interleaved)->activeFor($account, $this->clock->now()));

        $sql = array_column(array_merge(...array_values($queries->getData())), 'sql');
        self::assertSame(['five-hour' => 40.0, 'weekly' => 30.0], $ceilings);
        self::assertCount(1, $sql);
        self::assertIsString($sql[0]);
        self::assertStringStartsWith('SELECT', $sql[0]);
    }

    #[DataProvider('ceilingsThatAreNoPercentOfARange')]
    public function testACeilingOutsideOneToOneHundredIsRefused(float $ceiling): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, $ceiling, $this->clock->now()->modify('+1 hour'));
    }

    public function testTheBoundsOfTheRangeAreAccepted(): void
    {
        $low = new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 1.0, $this->clock->now());
        $high = new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 100.0, $this->clock->now());

        self::assertSame([1.0, 100.0], [$low->ceiling, $high->ceiling]);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function ceilingsThatAreNoPercentOfARange(): iterable
    {
        yield 'below one' => [0.99];
        yield 'above one hundred' => [100.01];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock(new DateTimeImmutable('2026-12-08T08:00:00Z'));
        $this->overrides = new DoctrineCeilingOverrides($entities);
    }

    private function place(UsageWindow $window, float $ceiling, string $until): void
    {
        $this->overrides->place(new CeilingOverrideRecord($this->claude('main'), $window, $ceiling, $this->clock->now()->modify($until)));
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    /**
     * @return array<string, float>
     */
    private function ceilingsOf(Account $account): array
    {
        return array_map(static fn (ActiveCeiling $ceiling): float => $ceiling->ceiling, $this->overrides->activeFor($account, $this->clock->now()));
    }
}
