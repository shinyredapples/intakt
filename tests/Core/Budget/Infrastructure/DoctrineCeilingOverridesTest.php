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
use Symfony\Component\Clock\ClockInterface;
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
        self::assertSame([], $this->overrides->activeFor($this->claude('spare')));
        self::assertSame([], $this->overrides->activeFor(new Account(Provider::Codex, 'main')));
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

        self::assertEquals(new DateTimeImmutable('2026-12-08T09:00:00Z'), $this->overrides->activeFor($this->claude('main'))['weekly']->until);
    }

    public function testBothWindowsAreJudgedAtOneMomentWhenTheClockCrossesTheirSharedExpiryDuringTheCall(): void
    {
        $expiry = new DateTimeImmutable('2026-12-08T08:01:00Z');
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnOnConsecutiveCalls($expiry->modify('-1 second'), $expiry);
        $overrides = new DoctrineCeilingOverrides($this->entities, $clock);
        $overrides->place(new CeilingOverrideRecord($this->claude('main'), UsageWindow::FiveHour, 50.0, $expiry));
        $overrides->place(new CeilingOverrideRecord($this->claude('main'), UsageWindow::Weekly, 60.0, $expiry));

        self::assertCount(2, $overrides->activeFor($this->claude('main')));
    }

    public function testAWriteBetweenTwoQueriesNeverMixesTheCeilingsOfTwoPlacements(): void
    {
        $this->place(UsageWindow::FiveHour, 95.0, '+1 hour');
        $this->place(UsageWindow::Weekly, 70.0, '+1 hour');
        $writer = $this->overrides;
        $account = $this->claude('main');
        $interleaved = new class($this->entities, static function () use ($writer, $account): void {
            $writer->place(new CeilingOverrideRecord($account, UsageWindow::FiveHour, 40.0, new DateTimeImmutable('2026-12-08T09:00:00Z')));
            $writer->place(new CeilingOverrideRecord($account, UsageWindow::Weekly, 30.0, new DateTimeImmutable('2026-12-08T09:00:00Z')));
        }) extends EntityManagerDecorator {
            private int $queries = 0;

            public function __construct(EntityManagerInterface $wrapped, private readonly Closure $write)
            {
                parent::__construct($wrapped);
            }

            #[Override]
            public function createQueryBuilder(): QueryBuilder
            {
                $this->writeBeforeTheSecondQuery();

                return parent::createQueryBuilder();
            }

            #[Override]
            public function createQuery(string $dql = ''): Query
            {
                $this->writeBeforeTheSecondQuery();

                return parent::createQuery($dql);
            }

            private function writeBeforeTheSecondQuery(): void
            {
                if (2 === ++$this->queries) {
                    ($this->write)();
                }
            }
        };

        $ceilings = array_map(static fn (ActiveCeiling $ceiling): float => $ceiling->ceiling, new DoctrineCeilingOverrides($interleaved, $this->clock)->activeFor($account));

        self::assertContains($ceilings, [['five-hour' => 95.0, 'weekly' => 70.0], ['five-hour' => 40.0, 'weekly' => 30.0]]);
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
        $this->overrides = new DoctrineCeilingOverrides($entities, $this->clock);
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
        return array_map(static fn (ActiveCeiling $ceiling): float => $ceiling->ceiling, $this->overrides->activeFor($account));
    }
}
