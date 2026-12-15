<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\MeasuredUse;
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
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideNotUnderstood;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;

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
        self::assertStringContainsString('Recorded a five-hour ceiling of 95% for claude_code.main until 2026-12-09 08:00:00 UTC. Start decisions and the account ranking use it until then, and from then on an older override still in force or else the configured ceiling. It ended no budget back-off. An override ends a budget back-off in effect only when it lifts the ceiling holding the account and runs for at least 5 minutes. A crash back-off can still hold the account until it ends.', $this->flat($override));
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

        self::assertSame(['weekly' => 92.5], new DoctrineCeilingOverrides($this->entities, $this->clock)->activeFor(new Account(Provider::Codex, 'spare'), $at)->under([], $at));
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

    public function testARelievingOverrideOfFourMinutesFiftyNineSecondsIsStoredAndKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:04:59Z');

        $override->assertCommandIsSuccessful();
        self::assertStringContainsString('It ended no budget back-off', $this->flat($override));
        self::assertSame(['2026-12-08 10:04:59'], array_column($this->storedRows(), 'until'));
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testARelievingOverrideOfExactlyFiveMinutesEndsTheBudgetBackOffAndAdmitsUntilItsExpiry(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T10:05:00Z');
        $admitted = $this->startGuard()->decide($this->main(), 0);
        $this->clock->pinAt('2026-12-08T10:05:00Z');

        self::assertStringContainsString('It ended the budget back-off. An override ends a budget back-off in effect only when it lifts the ceiling holding the account and runs for at least 5 minutes. A crash back-off can still hold the account until it ends.', $this->flat($override));
        self::assertSame([StartDecision::Start, StartDecision::AtCeiling], [$admitted, $this->startGuard()->decide($this->main(), 0)]);
    }

    // The competing command runs inside the first one's clock read when the account's lock is free then, because another worker could commit there; a held lock makes it wait, so it runs after.
    public function testAnOverrideCommittedByACompetingCommandIsAlwaysPlacedBeforeTheCommandThatWaitedForIt(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);
        $lock = self::getContainer()->get(AccountReadingLock::class);
        self::assertInstanceOf(AccountReadingLock::class, $lock);
        $competed = false;
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(function () use ($lock, &$competed): DateTimeImmutable {
            $placement = $this->clock->now();
            $probe = $lock->of($this->main());
            if ($probe->acquire(false)) {
                $probe->release();
                $this->competeAt('2026-12-08T10:00:01Z');
                $competed = true;
            }

            return $placement;
        });

        $status = $this->command($clock)(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()), $this->input('95'));
        if (!$competed) {
            $this->competeAt('2026-12-08T10:00:01Z');
        }

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([[95.0, '2026-12-08 10:00:00'], [91.0, '2026-12-08 10:00:01']], array_map(static fn (array $row): array => [$row['ceiling'], $row['placed_at']], $this->storedRows()));
    }

    // The decision reads the measured use and the store reads its clock inside the transaction just before the commit, so each read probes the account's lock there.
    public function testTheCommandHoldsTheAccountsLockThroughTheDecisionAndTheCommitAndReleasesItAfter(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);
        $services = self::getContainer();
        $lock = $services->get(AccountReadingLock::class);
        $measured = $services->get(MeasuredUse::class);
        $overrides = $services->get(CeilingOverrides::class);
        $pool = $services->get(EnabledAccounts::class);
        $ceilings = $services->getParameter(BudgetServices::CEILINGS);
        self::assertInstanceOf(AccountReadingLock::class, $lock);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        self::assertInstanceOf(CeilingOverrides::class, $overrides);
        self::assertInstanceOf(EnabledAccounts::class, $pool);
        $free = [];
        // Any read that finds the lock free marks its moment free, so a release partway through the decision is caught too.
        $probe = function (string $moment) use ($lock, &$free): void {
            $attempt = $lock->of($this->main());
            $acquired = $attempt->acquire(false);
            if ($acquired) {
                $attempt->release();
            }
            $free[$moment] = ($free[$moment] ?? false) || $acquired;
        };
        $probingUse = self::createStub(MeasuredUse::class);
        $probingUse->method('of')->willReturnCallback(static function (Account $account, UsageWindow $window, ?DateTimeImmutable $at = null) use ($measured, $probe): ?WindowUse {
            $probe('decision');

            return $measured->of($account, $window, $at);
        });
        $probingClock = self::createStub(ClockInterface::class);
        $probingClock->method('now')->willReturnCallback(function () use ($probe): DateTimeImmutable {
            $probe('commit');

            return $this->clock->now();
        });
        $command = new OverrideCeilingCommand(new DoctrineCeilingOverrides($this->entities, $probingClock), $this->clock, new CeilingStartGuard($probingUse, $this->clock, array_map(floatval(...), $ceilings), $overrides, $pool), $lock);

        $status = $command(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()), $this->input('95'));
        $probe('after');

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['decision' => false, 'commit' => false, 'after' => true], $free);
        self::assertSame([], $this->holds()->sharedInEffect());
    }

    public function testARelievingOverrideEndsTheBudgetBackOffAndKeepsACrashBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);
        $this->backOff(SharedHold::FailureBackOff);

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T11:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([SharedHold::FailureBackOff], $this->holds()->sharedInEffect());
        self::assertSame(StartDecision::FailureBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testAnOverrideForAnAccountWithRoomKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(80.0);
        $this->backOff(SharedHold::BudgetBackOff);

        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T11:00:00Z');

        self::assertStringContainsString('It ended no budget back-off', $this->flat($override));
        self::assertSame(StartDecision::BudgetBackedOff, $this->startGuard()->decide($this->main(), 0));
    }

    public function testAnOverrideThatLeavesTheAccountAtItsCeilingKeepsTheBudgetBackOff(): void
    {
        $this->readMainAt(92.0);
        $this->backOff(SharedHold::BudgetBackOff);

        $this->override('claude_code.main', 'five-hour', '91', '2026-12-08T11:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([SharedHold::BudgetBackOff], $this->holds()->sharedInEffect());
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

    // A ceiling that still holds the account at its reading of 92, so the competing override ends no back-off.
    private function competeAt(string $now): void
    {
        $this->clock->pinAt($now);
        $this->override('claude_code.main', 'five-hour', '91', '2026-12-08T11:00:00Z')->assertCommandIsSuccessful();
    }

    private function command(ClockInterface $clock): OverrideCeilingCommand
    {
        $services = self::getContainer();
        $overrides = $services->get(DoctrineCeilingOverrides::class);
        $guard = $services->get(CeilingStartGuard::class);
        $lock = $services->get(AccountReadingLock::class);
        self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
        self::assertInstanceOf(CeilingStartGuard::class, $guard);
        self::assertInstanceOf(AccountReadingLock::class, $lock);

        return new OverrideCeilingCommand($overrides, $clock, $guard, $lock);
    }

    private function input(string $ceiling): OverrideCeilingInput
    {
        $input = new OverrideCeilingInput();
        $input->account = 'claude_code.main';
        $input->window = 'five-hour';
        $input->ceiling = $ceiling;
        $input->until = '2026-12-08T11:00:00Z';

        return $input;
    }

    private function backOff(SharedHold $hold): void
    {
        $this->holds()->hold($hold, new DateTimeImmutable('2026-12-08T12:00:00Z'));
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
