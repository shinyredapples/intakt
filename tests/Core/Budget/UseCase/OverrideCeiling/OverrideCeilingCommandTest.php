<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\BudgetServices;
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
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideNotUnderstood;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(OverrideCeilingCommand::class)]
#[CoversClass(OverrideCeilingInput::class)]
#[CoversClass(OverrideNotUnderstood::class)]
#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(BudgetGuard::class)]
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

    public function testAnOverrideThatLiftsTheAccountEndsTheBudgetBackOffAndExpiresIntoTheCeilingAgain(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $before = $this->startGuard()->decide($this->main(), 0);

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();
        $placed = $this->startGuard()->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:20:00Z');

        self::assertSame([StartDecision::BudgetBackedOff, StartDecision::Start, StartDecision::AtCeiling], [$before, $placed, $this->startGuard()->decide($this->main(), 0)]);
    }

    public function testAnOverrideThatLiftsTheAccountKeepsTheCrashBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $this->hold(SharedHold::FailureBackOff, new DateTimeImmutable('2026-12-08T10:30:00Z'));

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();

        self::assertSame([StartDecision::FailureBackedOff, StartDecision::FailureBackedOff], [$this->startGuard()->decide($this->main(), 0), $this->startGuard()->decideMerge()]);
        $holds = self::getContainer()->get(Holds::class);
        self::assertInstanceOf(Holds::class, $holds);
        self::assertSame([SharedHold::FailureBackOff], $holds->sharedInEffect());
    }

    public function testAnOverrideThatLeavesTheAccountAtItsCeilingKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));

        $this->override('claude_code.main', 'five-hour', '91', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();

        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testABudgetBackOffPlacedAfterTheLiftingOverrideInTheSameSecondTakesEffect(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();

        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:30:00Z'));

        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testTwoOverridesOfTheSameAccountRunOneAfterTheOtherEndTheBudgetBackOffWhenTheSecondFreesTheAccount(): void
    {
        $this->readMainAt(92.0);
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $measured->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage(94.0, new DateTimeImmutable('2026-12-08T14:00:00Z'))));
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();
        $afterFirst = $this->startGuard()->decide($this->main(), 0);
        $this->override('claude_code.main', 'weekly', '99', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();

        self::assertSame([StartDecision::BudgetBackedOff, StartDecision::Start], [$afterFirst, $this->startGuard()->decide($this->main(), 0)]);
    }

    public function testAnOverrideThatTheWeeklyPaceStillHoldsAtItsCeilingKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        // A week a sixth gone at 40% is far ahead of its pace, so the five-hour window is paced to about 39% under the raised ceiling of 95 too.
        $measured->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage(40.0, new DateTimeImmutable('2026-12-14T08:00:00Z'))));
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:20:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringNotContainsString('a budget back-off in effect ended', $this->flat($override));
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    // The second override is tried from inside the first one's comparison, the moment two side-by-side commands would both read the old state, so only a forced order proves the lock covers it.
    public function testASecondOverrideOfTheAccountCannotTakeItsLockWhileTheFirstComparesAndWrites(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $store = new InMemoryStore();
        $secondGotTheLock = [];
        $storedAtRelease = [];
        $command = $this->commandContending($store, static function () use ($store, &$secondGotTheLock): void {
            $secondGotTheLock[] = new LockFactory($store)->createLock('intakt-budget-override-claude_code.main')->acquire(false);
        }, $storedAtRelease);

        $tester = new CommandTester($command);
        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:20:00Z']);

        $tester->assertCommandIsSuccessful();
        self::assertNotSame([], $secondGotTheLock);
        self::assertSame([false], array_unique($secondGotTheLock));
        self::assertSame([1], $storedAtRelease);
        self::assertTrue(new LockFactory($store)->createLock('intakt-budget-override-claude_code.main')->acquire(false));
    }

    // A real second command runs while the first one is between its comparison and its write: it is refused the lock and stores nothing, and run again after the first it sees the first override and so ends the back-off the pair frees.
    public function testASecondCommandThatContendsWhileTheFirstComparesStoresNothingAndThenSeesTheFirstOverride(): void
    {
        $this->readMainAt(92.0);
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $measured->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage(94.0, new DateTimeImmutable('2026-12-08T14:00:00Z'))));
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $store = new InMemoryStore();
        $refused = [];
        $storedByTheSecond = [];
        $ran = false;
        $second = function () use ($store, &$refused, &$storedByTheSecond, &$ran): void {
            if ($ran) {
                return;
            }

            $ran = true;
            $guard = self::getContainer()->get(CeilingStartGuard::class);
            $overrides = self::getContainer()->get(DoctrineCeilingOverrides::class);
            self::assertInstanceOf(CeilingStartGuard::class, $guard);
            self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
            $refusing = new readonly class($store, function () use (&$refused): void {
                $refused[] = true;
            }) implements PersistingStoreInterface {
                public function __construct(private InMemoryStore $inner, private Closure $onRefusal)
                {
                }

                #[Override]
                public function save(Key $key): void
                {
                    try {
                        $this->inner->save($key);
                    } catch (LockConflictedException $conflict) {
                        ($this->onRefusal)();

                        throw new LogicException('The account lock is held.', 0, $conflict);
                    }
                }

                #[Override]
                public function delete(Key $key): void
                {
                    $this->inner->delete($key);
                }

                #[Override]
                public function exists(Key $key): bool
                {
                    return $this->inner->exists($key);
                }

                #[Override]
                public function putOffExpiration(Key $key, float $ttl): void
                {
                    $this->inner->putOffExpiration($key, $ttl);
                }
            };
            $application = new ConsoleApplication();
            $application->addCommand(new OverrideCeilingCommand($overrides, $guard, $this->clock, new LockFactory($refusing)));
            $tester = new CommandTester($application->find('intakt:budget:override'));
            try {
                $tester->execute(['account' => 'claude_code.main', 'window' => 'weekly', 'ceiling' => '99', 'until' => '2026-12-08T10:20:00Z']);
            } catch (Exception) {
                $storedByTheSecond = $this->storedRows();
            }
        };
        $storedAtRelease = [];
        $first = new CommandTester($this->commandContending($store, $second, $storedAtRelease));
        $first->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:20:00Z']);
        $first->assertCommandIsSuccessful();
        $afterFirst = $this->startGuard()->decide($this->main(), 0);

        $this->override('claude_code.main', 'weekly', '99', '2026-12-08T10:20:00Z')->assertCommandIsSuccessful();

        self::assertSame([true], array_unique($refused));
        self::assertSame([], $storedByTheSecond);
        self::assertSame([StartDecision::BudgetBackedOff, StartDecision::Start], [$afterFirst, $this->startGuard()->decide($this->main(), 0)]);
    }

    public function testAnExpiryThatPassesWhileTheCommandWaitsForTheAccountLockIsRefusedAndStoresNothing(): void
    {
        $this->readMainAt(92.0);
        $this->hold(SharedHold::BudgetBackOff, new DateTimeImmutable('2026-12-08T11:00:00Z'));
        $clock = $this->clock;
        $waiting = new readonly class(new InMemoryStore(), static function () use ($clock): void {
            $clock->pinAt('2026-12-08T10:30:00Z');
        }) implements PersistingStoreInterface {
            public function __construct(private InMemoryStore $inner, private Closure $afterWait)
            {
            }

            #[Override]
            public function save(Key $key): void
            {
                $this->inner->save($key);
                ($this->afterWait)();
            }

            #[Override]
            public function delete(Key $key): void
            {
                $this->inner->delete($key);
            }

            #[Override]
            public function exists(Key $key): bool
            {
                return $this->inner->exists($key);
            }

            #[Override]
            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->inner->putOffExpiration($key, $ttl);
            }
        };
        $guard = self::getContainer()->get(CeilingStartGuard::class);
        $overrides = self::getContainer()->get(DoctrineCeilingOverrides::class);
        self::assertInstanceOf(CeilingStartGuard::class, $guard);
        self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
        $application = new ConsoleApplication();
        $application->addCommand(new OverrideCeilingCommand($overrides, $guard, $this->clock, new LockFactory($waiting)));
        $tester = new CommandTester($application->find('intakt:budget:override'));

        $tester->execute(['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T10:20:00Z']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([], $this->storedRows());
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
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
    private function readMainAt(float $fiveHour): void
    {
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $measured->record(new WindowReading($this->main(), UsageWindow::FiveHour, new Usage($fiveHour, new DateTimeImmutable('2026-12-08T12:00:00Z'))));
        $measured->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage(10.0, new DateTimeImmutable('2026-12-14T08:00:00Z'))));
    }

    /**
     * @param list<int> $storedAtRelease
     */
    private function commandContending(InMemoryStore $store, Closure $onRead, array &$storedAtRelease): Command
    {
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $contending = new readonly class($measured, $onRead) implements MeasuredUse {
            public function __construct(private MeasuredUse $inner, private Closure $onRead)
            {
            }

            #[Override]
            public function record(WindowReading $reading): ReadingOutcome
            {
                return $this->inner->record($reading);
            }

            #[Override]
            public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse
            {
                ($this->onRead)();

                return $this->inner->of($account, $window, $at);
            }
        };
        $releasing = new readonly class($store, function () use (&$storedAtRelease): void {
            $storedAtRelease[] = count($this->storedRows());
        }) implements PersistingStoreInterface {
            public function __construct(private InMemoryStore $inner, private Closure $beforeRelease)
            {
            }

            #[Override]
            public function save(Key $key): void
            {
                $this->inner->save($key);
            }

            #[Override]
            public function delete(Key $key): void
            {
                ($this->beforeRelease)();
                $this->inner->delete($key);
            }

            #[Override]
            public function exists(Key $key): bool
            {
                return $this->inner->exists($key);
            }

            #[Override]
            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->inner->putOffExpiration($key, $ttl);
            }
        };
        $overrides = self::getContainer()->get(DoctrineCeilingOverrides::class);
        self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
        $ceilings = array_map(static fn (int $ceiling): float => $ceiling, self::getContainer()->getParameter(BudgetServices::CEILINGS));
        $guard = new CeilingStartGuard($contending, $this->clock, $ceilings, $overrides);
        $application = new ConsoleApplication();
        $application->addCommand(new OverrideCeilingCommand($overrides, $guard, $this->clock, new LockFactory($releasing)));

        return $application->find('intakt:budget:override');
    }

    private function hold(SharedHold $hold, DateTimeImmutable $until): void
    {
        $holds = self::getContainer()->get(Holds::class);
        self::assertInstanceOf(Holds::class, $holds);
        $holds->hold($hold, $until);
    }

    private function startGuard(): StartGuard
    {
        $guard = self::getContainer()->get(StartGuard::class);
        self::assertInstanceOf(StartGuard::class, $guard);

        return $guard;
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
