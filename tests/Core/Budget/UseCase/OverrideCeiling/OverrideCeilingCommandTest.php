<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideNotUnderstood;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\BeforeADatabaseStep;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(OverrideCeilingCommand::class)]
#[CoversClass(OverrideCeilingInput::class)]
#[CoversClass(OverrideNotUnderstood::class)]
#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(AccountReadingLock::class)]
#[UsesClass(BudgetGuard::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(ActiveCeilingOverrides::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(CeilingOverrideAccountTooLong::class)]
#[UsesClass(Account::class)]
#[UsesClass(UsageWindow::class)]
final class OverrideCeilingCommandTest extends KernelTestCase
{
    private const string NOW = '2026-12-08T10:00:00Z';

    private EntityManagerInterface $entities;
    private PinnableClock $clock;

    public function testTheCommandRecordsTheCeilingOfTheAccountsWindowUntilItsUtcExpiry(): void
    {
        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-09T08:00:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringContainsString('Recorded a five-hour ceiling of 95% for claude_code.main until 2026-12-09 08:00:00 UTC. Start decisions and the account ranking use it until then, and from then on an older override still in force or else the configured ceiling.', $this->flat($override));
        self::assertSame([[
            'provider' => 'claude_code',
            'account' => 'main',
            'usage_window' => 'five-hour',
            'ceiling' => 95.0,
            'until' => '2026-12-09 08:00:00',
            'placed_at' => '2026-12-08 10:00:00',
        ]], $this->storedRows());
    }

    public function testTheCommandTakesAFractionalCeilingOfTheWeeklyWindow(): void
    {
        $this->override('codex.spare', 'weekly', '92.5', '2026-12-08T10:00:01Z')->assertCommandIsSuccessful();

        $at = new DateTimeImmutable('2026-12-08T10:00:00Z');

        self::assertSame(['weekly' => 92.5], new DoctrineCeilingOverrides($this->entities)->activeFor(new Account(Provider::Codex, 'spare'), $at)->under([], $at));
    }

    public function testTheContainersStartGuardAdmitsUnderTheStoredRaisedCeilingAndRefusesFromItsExpiry(): void
    {
        $this->readMainAt(92.0);
        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();
        $guard = self::getContainer()->get(CeilingStartGuard::class);
        self::assertInstanceOf(CeilingStartGuard::class, $guard);

        $admitted = $guard->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:19:59Z');
        $beforeExpiry = $guard->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:20:00Z');

        self::assertSame([StartDecision::Start, StartDecision::Start, StartDecision::AtCeiling], [$admitted, $beforeExpiry, $guard->decide($this->main(), 0)]);
    }

    public function testTheContainersRankingKeepsTheAccountUnderTheStoredRaisedCeilingAndLeavesItOutFromItsExpiry(): void
    {
        $this->readMainAt(92.0);
        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();
        $ranking = self::getContainer()->get(AccountRanking::class);
        self::assertInstanceOf(AccountRanking::class, $ranking);

        $before = $ranking->rank([$this->main()]);
        $this->clock->pinAt('2026-12-08T10:20:00Z');
        $after = $ranking->rank([$this->main()]);

        self::assertEquals([[$this->main()], []], [$before->inOrder, $before->leftOut]);
        self::assertEquals([[], [new LeftOutAccount($this->main(), LeftOutCause::AtShortWindowCeiling, new DateTimeImmutable('2026-12-08T12:00:00Z'))]], [$after->inOrder, $after->leftOut]);
    }

    public function testARelievingOverrideEndsTheBudgetBackOffSoAFirstStartIsAdmittedUntilItsExpiry(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));
        $backedOff = $this->startGuard()->decide($this->main(), 0);

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z');
        $admitted = $this->startGuard()->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:20:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringContainsString('The budget back-off in effect has ended, because the account is below its ceilings under this one and it lasts at least 5 minutes (a crash back-off can still hold it).', $this->flat($override));
        self::assertSame([['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
        self::assertSame([StartDecision::BudgetBackedOff, StartDecision::Start, StartDecision::AtCeiling], [$backedOff, $admitted, $this->startGuard()->decide($this->main(), 0)]);
    }

    public function testARelievingOverrideKeepsTheCrashBackOffInEffectUntilItsEndAndEndsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::FailureBackOff, new DateTimeImmutable('2026-12-08T10:15:00Z'));
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T11:00:00Z')->assertCommandIsSuccessful();
        $crashed = $this->startGuard()->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:15:00Z');

        self::assertSame([['failure-back-off', '2026-12-08 10:15:00'], ['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
        self::assertSame([StartDecision::FailureBackedOff, StartDecision::Start], [$crashed, $this->startGuard()->decide($this->main(), 0)]);
    }

    public function testAnOverrideOfAnAccountThatCouldAlreadyStartIsStoredAndLeavesTheBudgetBackOffInEffect(): void
    {
        $this->readMainAt(80.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T11:00:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringNotContainsString('back-off', $this->flat($override));
        self::assertSame([95.0], array_column($this->storedRows(), 'ceiling'));
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testARaiseThatLeavesTheAccountHeldByItsOtherWindowLeavesTheBudgetBackOffInEffect(): void
    {
        $this->readMainAt(92.0, 91.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T11:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([95.0], array_column($this->storedRows(), 'ceiling'));
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
    }

    // The other worker commits on its own connection once the command has read the positions, because its back-off rests on a reading the owner's decision never saw.
    public function testABudgetBackOffCommittedDuringTheReliefDecisionStaysInEffect(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams());
        $otherWorker = new DoctrineHolds(new EntityManager($connection, $this->entities->getConfiguration()), $this->clock);
        $measured = new AnotherWorkerBacksOffDuringTheDecision($this->measured(), static function () use ($otherWorker): void {
            $otherWorker->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));
        });
        $overrides = new DoctrineCeilingOverrides($this->entities);
        $command = new OverrideCeilingCommand($overrides, new CeilingStartGuard($measured, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], $overrides), new AccountReadingLock(new LockFactory(new InMemoryStore())), $this->clock);
        $tester = new CommandTester(new Command(null, $command));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T11:30:00Z']);

        $tester->assertCommandIsSuccessful();
        self::assertSame([['budget-back-off', '2026-12-08 10:00:00'], ['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testAnOverrideThatExpiresDuringTheReliefDecisionLeavesTheBudgetBackOffInEffect(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $clock = $this->clock;
        $measured = new AnotherWorkerBacksOffDuringTheDecision($this->measured(), static function () use ($clock): void {
            $clock->pinAt('2026-12-08T10:05:01Z');
        });
        $overrides = new DoctrineCeilingOverrides($this->entities);
        $command = new OverrideCeilingCommand($overrides, new CeilingStartGuard($measured, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], $overrides), new AccountReadingLock(new LockFactory(new InMemoryStore())), $this->clock);
        $tester = new CommandTester(new Command(null, $command));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:05:00Z']);

        self::assertSame([['budget-back-off', '2026-12-08 11:00:00']], $this->storedHolds());
        self::assertStringNotContainsString('has ended', $tester->getDisplay());
    }

    public function testAnOverrideThatWouldRelieveTheAccountButEndsUnderFiveMinutesLaterKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:04:59Z');

        $override->assertCommandIsSuccessful();
        self::assertStringNotContainsString('back-off', $this->flat($override));
        self::assertSame([95.0], array_column($this->storedRows(), 'ceiling'));
        self::assertSame([['budget-back-off', '2026-12-08 12:00:00']], $this->storedHolds());
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testARelievingOverrideThatEndsExactlyFiveMinutesLaterEndsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T12:00:00Z'));

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:05:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringContainsString('it lasts at least 5 minutes', $this->flat($override));
        self::assertSame([['budget-back-off', '2026-12-08 10:00:00']], $this->storedHolds());
        self::assertSame(StartDecision::Start, $this->startGuard()->decide($this->main(), 0));
    }

    // A write that fails proves the shorter override never touches the back-off, so no other worker can see it cleared and nothing has to put it back.
    public function testAnOverrideUnderFiveMinutesNeverWritesTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $tester = $this->overrideCommandWith(BeforeADatabaseStep::statementStartingWith('UPDATE budget_shared_hold ', static function (): void {
            throw new RuntimeException('The budget back-off was written.');
        }));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:00:01Z']);

        $tester->assertCommandIsSuccessful();
        self::assertCount(1, $this->storedRows());
        self::assertSame([['budget-back-off', '2026-12-08 11:00:00']], $this->storedHolds());
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testAnOverrideThatExpiresDuringItsInsertLeavesTheBudgetBackOffInEffect(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $clock = $this->clock;
        $this->entities->getEventManager()->addEventListener([Events::postPersist], new readonly class($clock) {
            public function __construct(private PinnableClock $clock)
            {
            }

            public function postPersist(): void
            {
                $this->clock->pinAt('2026-12-08T10:05:01Z');
            }
        });
        $overrides = new DoctrineCeilingOverrides($this->entities);
        $command = new OverrideCeilingCommand($overrides, new CeilingStartGuard($this->measured(), $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], $overrides), new AccountReadingLock(new LockFactory(new InMemoryStore())), $this->clock);
        $tester = new CommandTester(new Command(null, $command));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:05:00Z']);

        self::assertSame([['budget-back-off', '2026-12-08 11:00:00']], $this->storedHolds());
        self::assertStringNotContainsString('has ended', $tester->getDisplay());
    }

    public function testAnOverrideThatExpiresDuringTheHoldUpdateLeavesTheBudgetBackOffInEffect(): void
    {
        $this->readMainAt(92.0);
        $this->holds()->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $clock = $this->clock;
        $tester = $this->overrideCommandWith(BeforeADatabaseStep::statementStartingWith('UPDATE budget_shared_hold ', static function () use ($clock): void {
            $clock->pinAt('2026-12-08T10:05:01Z');
        }));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:05:00Z']);

        $tester->assertCommandIsSuccessful();
        self::assertSame([['budget-back-off', '2026-12-08 11:00:00']], $this->storedHolds());
        self::assertCount(1, $this->storedRows());
        self::assertStringNotContainsString('has ended', $tester->getDisplay());
    }

    #[TestWith(['main'], 'no provider')]
    #[TestWith(['nobody.main'], 'an unknown provider')]
    #[TestWith(['claude_code.Main'], 'a name outside the pattern')]
    #[TestWith(['claude_code.'], 'an empty name')]
    public function testTheCommandRefusesAnAccountThatIsNoProviderAndNameAndStoresNothing(string $account): void
    {
        $this->assertRefused($this->override($account, 'five-hour', '95', '2026-12-09T08:00:00Z'), 'an account is written as provider.name');
    }

    public function testTheCommandRefusesAnUnknownWindowAndStoresNothing(): void
    {
        $this->assertRefused($this->override('claude_code.main', 'daily', '95', '2026-12-09T08:00:00Z'), 'a window is one of five-hour, weekly');
    }

    public function testTheCommandPrintsARefusedValueAsTypedWithoutEscapes(): void
    {
        $this->assertRefused($this->override('claude_code.main', '<info>daily</info>', '95', '2026-12-09T08:00:00Z'), '"<info>daily</info>" is not understood');
    }

    #[TestWith(['0.99'], 'below one')]
    #[TestWith(['100.01'], 'above a hundred')]
    #[TestWith(['0.99999999999999999999'], 'below one by less than a float tells apart')]
    #[TestWith(['100.00000000000000000001'], 'above a hundred by less than a float tells apart')]
    #[TestWith(['92.123'], 'three decimals')]
    #[TestWith(['100.000'], 'a hundred with three decimals')]
    #[TestWith(['0'], 'zero')]
    #[TestWith(['-5'], 'negative')]
    #[TestWith(['1e2'], 'an exponent')]
    #[TestWith([' 95'], 'leading space')]
    #[TestWith(['NAN'], 'not a number')]
    #[TestWith(['INF'], 'infinite')]
    #[TestWith(['ninety'], 'words')]
    public function testTheCommandRefusesACeilingThatIsNoPercentFromOneToAHundredAndStoresNothing(string $ceiling): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', $ceiling, '2026-12-09T08:00:00Z'), 'a ceiling is a percent from 1 to 100 with at most two decimals');
    }

    #[TestWith(['1'], 'one')]
    #[TestWith(['100'], 'a hundred')]
    #[TestWith(['100.00'], 'a hundred with zero decimals')]
    #[TestWith(['92.25'], 'two decimals')]
    public function testTheCommandTakesACeilingFromOneToAHundredWithAtMostTwoDecimals(string $ceiling): void
    {
        $this->override('claude_code.main', 'five-hour', $ceiling, '2026-12-09T08:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([(float) $ceiling], array_column($this->storedRows(), 'ceiling'));
    }

    #[TestWith(['tomorrow'], 'words')]
    #[TestWith(['+2 hours'], 'a span')]
    #[TestWith(['2026-12-09T08:00Z'], 'no seconds')]
    #[TestWith(['2026-12-09 08:00:00Z'], 'no T')]
    #[TestWith(['2026-12-09T08:00:00'], 'no zone')]
    #[TestWith(['2026-12-09T08:00:00+00:00'], 'an offset')]
    #[TestWith(['2026-12-09T08:00:00+02:00'], 'another offset')]
    #[TestWith(['2027-02-30T08:00:00Z'], 'February 30')]
    #[TestWith(['2026-13-01T08:00:00Z'], 'month 13')]
    #[TestWith(['2026-12-09T24:00:00Z'], 'hour 24')]
    #[TestWith(['2026-12-09T08:60:00Z'], 'minute 60')]
    #[TestWith(['+10000-01-01T00:00:00Z'], 'past the year 9999')]
    #[TestWith(["2026-12-09T08:00:00Z\n"], 'a trailing newline')]
    public function testTheCommandRefusesAnExpiryThatIsNoUtcTimeAndStoresNothing(string $until): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', '95', $until), 'give the expiry as a UTC time such as 2026-12-09T08:00:00Z');
    }

    #[TestWith(['2026-12-08T10:00:00Z'], 'now')]
    #[TestWith(['2026-12-08T09:59:59Z'], 'a second ago')]
    public function testTheCommandRefusesAnExpiryThatIsNotAheadOfNowAndStoresNothing(string $until): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', '95', $until), 'not ahead of now');
    }

    public function testTheCommandTakesTheLastExpiryTheDatabaseCanStore(): void
    {
        $this->override('claude_code.main', 'five-hour', '95', '9999-12-31T23:59:59Z')->assertCommandIsSuccessful();

        self::assertSame(['9999-12-31 23:59:59'], array_column($this->storedRows(), 'until'));
    }

    public function testTheCommandStoresAnAccountNameOfTwoHundredFiftyFiveCharacters(): void
    {
        $name = 'a'.str_repeat('b', 254);

        $this->override('claude_code.'.$name, 'five-hour', '95', '2026-12-09T08:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([$name], array_column($this->storedRows(), 'account'));
    }

    public function testTheCommandRefusesAnAccountNameOfTwoHundredFiftySixCharactersAndStoresNothing(): void
    {
        $this->assertRefused($this->override('claude_code.a'.str_repeat('b', 255), 'five-hour', '95', '2026-12-09T08:00:00Z'), 'longer than 255 characters');
    }

    protected function setUp(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::NOW);
        $this->clock = $clock;
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
    }

    // Variadic, so each call reads like the command line it stands for: account, window, ceiling, until.
    private function override(string ...$arguments): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find('intakt:budget:override'));
        $tester->execute(array_combine(['account', 'window', 'ceiling', 'until'], $arguments));

        return $tester;
    }

    // Between the configured five-hour ceiling of 90 and the override of 95, so only the override decides, and the week stays far below its pace.
    private function readMainAt(float $fiveHour, float $weekly = 10.0): void
    {
        $measured = $this->measured();
        self::assertSame([ReadingOutcome::Recorded, ReadingOutcome::Recorded], [
            $measured->record(new WindowReading($this->main(), UsageWindow::FiveHour, new Usage($fiveHour, new DateTimeImmutable('2026-12-08T12:00:00Z')))),
            $measured->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage($weekly, new DateTimeImmutable('2026-12-14T08:00:00Z')))),
        ]);
    }

    // A connection of its own, because the owner's command runs in a process of its own and the middleware must stall it on every database CI runs, not only SQLite.
    private function overrideCommandWith(BeforeADatabaseStep $step): CommandTester
    {
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([$step]));
        $overrides = new DoctrineCeilingOverrides(new EntityManager($connection, $this->entities->getConfiguration()));
        $command = new OverrideCeilingCommand($overrides, new CeilingStartGuard($this->measured(), $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], $overrides), new AccountReadingLock(new LockFactory(new InMemoryStore())), $this->clock);

        return new CommandTester(new Command(null, $command));
    }

    private function measured(): MeasuredUse
    {
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);

        return $measured;
    }

    private function holds(): Holds
    {
        $holds = self::getContainer()->get(Holds::class);
        self::assertInstanceOf(Holds::class, $holds);

        return $holds;
    }

    private function startGuard(): StartGuard
    {
        $guard = self::getContainer()->get(StartGuard::class);
        self::assertInstanceOf(StartGuard::class, $guard);

        return $guard;
    }

    /**
     * @return list<list<mixed>>
     */
    private function storedHolds(): array
    {
        return $this->entities->getConnection()->fetchAllNumeric('SELECT hold, until FROM budget_shared_hold ORDER BY position');
    }

    private function main(): Account
    {
        return new Account(Provider::ClaudeCode, 'main');
    }

    private function assertRefused(CommandTester $override, string $reason): void
    {
        self::assertSame(Command::FAILURE, $override->getStatusCode());
        self::assertStringContainsString($reason, $this->flat($override));
        self::assertStringContainsString('nothing was recorded', $this->flat($override));
        self::assertSame([], $this->storedRows());
    }

    // SymfonyStyle wraps its blocks, so the display is read as one line.
    private function flat(CommandTester $tester): string
    {
        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedRows(): array
    {
        $rows = $this->entities->getConnection()->fetchAllAssociative('SELECT provider, account, usage_window, ceiling, until, placed_at FROM budget_ceiling_override ORDER BY position');

        return array_map(static function (array $row): array {
            self::assertIsNumeric($row['ceiling']);

            return array_replace($row, ['ceiling' => (float) $row['ceiling']]);
        }, $rows);
    }
}
