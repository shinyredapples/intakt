<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\ActiveCeiling;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\NoCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('persistence')]
#[CoversClass(OverrideCeilingCommand::class)]
#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(OverrideCeilingInput::class)]
#[UsesClass(ActiveCeiling::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(CeilingOverrideRefused::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(NoCeilingOverrides::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class OverrideCeilingCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private CommandTester $command;

    public function testTheOwnerSetsACeilingAndTheCommandReportsItsScopeAndExpiry(): void
    {
        $this->override(['window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T09:00:00Z']);

        $this->command->assertCommandIsSuccessful();
        self::assertStringContainsString('The five-hour ceiling of claude_code.main is 95% until 2026-12-08T09:00:00Z.', $this->flat());
        self::assertSame(1, $this->rows());
    }

    public function testAnExpiryWithAnOffsetIsStoredAsUtc(): void
    {
        $this->override(['window' => 'weekly', 'ceiling' => '80', 'until' => '2026-12-08T11:00:00+02:00']);

        self::assertStringContainsString('until 2026-12-08T09:00:00Z', $this->flat());
    }

    /**
     * @param array<string, string> $change
     */
    #[DataProvider('refusedInputs')]
    public function testInputTheRuleRefusesFailsAndStoresNothing(array $change, string $reason): void
    {
        $this->override($change);

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertStringContainsString($reason, $this->flat());
        self::assertSame(0, $this->rows());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedInputs(): iterable
    {
        yield 'no provider' => [['account' => 'main'], 'is not an account key'];
        yield 'unknown provider' => [['account' => 'nobody.main'], 'is not an account key'];
        yield 'bad account name' => [['account' => 'claude_code.Main'], 'is not an account key'];
        yield 'unknown window' => [['window' => 'daily'], 'is not a usage window'];
        yield 'zero percent' => [['ceiling' => '0'], 'is not a ceiling'];
        yield 'over one hundred' => [['ceiling' => '101'], 'is not a ceiling'];
        yield 'not a number' => [['ceiling' => 'high'], 'is not a ceiling'];
        yield 'infinite' => [['ceiling' => '1e999'], 'is not a ceiling'];
        yield 'malformed expiry' => [['until' => 'tomorrow-ish'], 'is not a time in the future'];
        yield 'impossible date' => [['until' => '2026-12-32T00:00:00Z'], 'is not a time in the future'];
        yield 'expiry now' => [['until' => '2026-12-08T08:00:00Z'], 'is not a time in the future'];
        yield 'expiry in the past' => [['until' => '2026-12-08T07:59:59Z'], 'is not a time in the future'];
        yield 'offset minutes past fifty-nine' => [['until' => '2030-01-01T00:00:00+00:99'], 'is not a time in the future'];
        yield 'offset hours past twenty-three' => [['until' => '2030-01-01T00:00:00+24:00'], 'is not a time in the future'];
        yield 'leap day of a common year' => [['until' => '2030-02-29T00:00:00Z'], 'is not a time in the future'];
        yield 'space before the zone' => [['until' => '2030-01-01T00:00:00 Z'], 'is not a time in the future'];
        yield 'past year 9999 in UTC' => [['until' => '9999-12-31T23:59:59-01:00'], 'is not a time in the future'];
        yield 'space before the percent' => [['ceiling' => ' 95'], 'is not a ceiling'];
    }

    public function testAnAccountNameLongerThanItsColumnIsRefusedAndNothingIsStored(): void
    {
        $this->override(['account' => 'claude_code.'.str_repeat('a', CeilingOverrideRecord::ACCOUNT_LENGTH + 1)]);

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertStringContainsString('The account name is 256 characters long: write one of at most 255 characters.', $this->flat());
        self::assertSame(0, $this->rows());
    }

    public function testAnAccountNameAsLongAsItsColumnIsStoredWhole(): void
    {
        $name = str_repeat('a', CeilingOverrideRecord::ACCOUNT_LENGTH);
        $this->override(['account' => 'claude_code.'.$name]);

        $this->command->assertCommandIsSuccessful();
        self::assertArrayHasKey('five-hour', new DoctrineCeilingOverrides($this->entities)->activeFor(new Account(Provider::ClaudeCode, $name), $this->clock->now()));
    }

    public function testAShortResetAtARaisedLongOverridesExpiryReportsTheLongWindowsReset(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 95.0, 92.0);
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T11:00:00Z']);
        $guard = $this->guard();

        $room = $guard->roomOf($account);
        $this->clock->sleep(3 * 3600);

        self::assertSame(UsageWindow::Weekly, $room->atCeiling);
        self::assertEquals(new DateTimeImmutable('2026-12-09T08:00:00Z'), $room->resetsAt);
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));
    }

    public function testADecisionWhileTheShortResetAndTheRaisedLongOverridesExpiryPassJudgesBothAtOneInstant(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 95.0, 92.0);
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T11:00:00Z']);

        self::assertSame(StartDecision::AtCeiling, $this->guard($this->crossing(new DateTimeImmutable('2026-12-08T11:00:00Z')))->decide($account, 0));
    }

    public function testADecisionWhileTheLongResetAndTheRaisedShortOverridesExpiryPassJudgesBothAtOneInstant(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(92.0, $this->clock->now()->modify('+5 hours'))));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage(95.0, $this->clock->now()->modify('+3 hours'))));
        $this->override(['window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T11:00:00Z']);

        self::assertSame(StartDecision::AtCeiling, $this->guard($this->crossing(new DateTimeImmutable('2026-12-08T11:00:00Z')))->decide($account, 0));
    }

    public function testDecideAndRoomOfEachReadTheClockOnce(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 95.0, 92.0);
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T11:00:00Z']);
        $counting = self::createStub(ClockInterface::class);
        $reads = 0;
        $now = $this->clock->now();
        $counting->method('now')->willReturnCallback(static function () use (&$reads, $now): DateTimeImmutable {
            ++$reads;

            return $now;
        });
        $guard = $this->guard($counting);

        $guard->decide($account, 0);
        $byDecide = $reads;
        $guard->roomOf($account);

        self::assertSame([1, 1], [$byDecide, $reads - $byDecide]);
    }

    public function testRoomOfOnAClockThatMovesDuringTheCallJudgesItsFirstInstant(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        // A fresh reading, because roomOf() trusts only readings of the last half hour.
        $this->clock->modify('2026-12-08T10:59:00Z');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(95.0, new DateTimeImmutable('2026-12-08T11:00:00Z'))));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage(92.0, new DateTimeImmutable('2026-12-09T08:00:00Z'))));
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T11:00:00Z']);

        $room = $this->guard($this->crossing(new DateTimeImmutable('2026-12-08T11:00:00Z')))->roomOf($account);

        self::assertSame(UsageWindow::Weekly, $room->atCeiling);
        self::assertEquals(new DateTimeImmutable('2026-12-09T08:00:00Z'), $room->resetsAt);
    }

    public function testAReadingWithoutAResetCannotAgeOutAfterTheDecisionInstant(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $expiry = new DateTimeImmutable('2026-12-08T13:00:00Z');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(95.0, null)));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage(92.0, $expiry->modify('+21 hours'))));
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T13:00:00Z']);
        // The store's clock is already at the expiry, because the store measures a reading's age on its own clock, read after the guard's.
        $this->clock->modify('2026-12-08T13:00:00Z');

        self::assertSame(StartDecision::AtCeiling, $this->guard($this->crossing($expiry))->decide($account, 0));
    }

    public function testTheInferredResetWinsOverALaterPaceRelease(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(70.0, null)));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage(80.0, $this->clock->now()->modify('+4 days'))));
        $this->override(['window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-11T08:00:00Z']);
        $guard = $this->guard();

        $room = $guard->roomOf($account);
        $this->clock->sleep(5 * 3600 - 1);
        $heldUntilTheLastSecond = $guard->decide($account, 0);
        $this->clock->sleep(1);

        self::assertEquals(new DateTimeImmutable('2026-12-08T13:00:00Z'), $room->resetsAt);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], [$heldUntilTheLastSecond, $guard->decide($account, 0)]);
    }

    public function testALaterLongResetNamesTheLongWindowOverAnInferredShortReset(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(70.0, null)));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage(95.0, $this->clock->now()->modify('+1 day'))));
        $this->override(['window' => 'five-hour', 'ceiling' => '50', 'until' => '2026-12-11T08:00:00Z']);

        $room = $this->guard()->roomOf($account);

        self::assertSame(UsageWindow::Weekly, $room->atCeiling);
        self::assertEquals(new DateTimeImmutable('2026-12-09T08:00:00Z'), $room->resetsAt);
    }

    public function testAReadingWithoutAResetIsReleasedWhenItAgesOutBeforeALoweredOverrideEnds(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(70.0, null)));
        $this->override(['ceiling' => '50', 'until' => '2026-12-08T14:00:00Z']);
        $guard = $this->guard();

        $room = $guard->roomOf($account);
        $this->clock->sleep(5 * 3600 - 1);
        $heldUntilTheLastSecond = $guard->decide($account, 0);
        $this->clock->sleep(1);

        self::assertEquals(new DateTimeImmutable('2026-12-08T13:00:00Z'), $room->resetsAt);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], [$heldUntilTheLastSecond, $guard->decide($account, 0)]);
    }

    public function testTheGuardOfTheContainerUsesTheStoredOverrides(): void
    {
        $guard = self::getContainer()->get(CeilingStartGuard::class);
        self::assertInstanceOf(CeilingStartGuard::class, $guard);
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $account = new Account(Provider::ClaudeCode, 'main');
        foreach (UsageWindow::cases() as $window) {
            self::assertSame(ReadingOutcome::Recorded, $measured->record(new WindowReading($account, $window, new Usage(30.0, $clock->now()->modify('+2 hours')))));
        }

        self::assertSame(StartDecision::Start, $guard->decide($account, 0));
        $overrides = self::getContainer()->get(CeilingOverrides::class);
        self::assertInstanceOf(CeilingOverrides::class, $overrides);
        $overrides->place(new CeilingOverrideRecord($account, UsageWindow::FiveHour, 20.0, $clock->now()->modify('+1 hour')));
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));
    }

    public function testTheLastSecondOfYear9999IsAccepted(): void
    {
        $this->override(['until' => '9999-12-31T23:59:59Z']);

        $this->command->assertCommandIsSuccessful();
        self::assertArrayHasKey('five-hour', new DoctrineCeilingOverrides($this->entities)->activeFor(new Account(Provider::ClaudeCode, 'main'), $this->clock->now()));
    }

    public function testALoweredCeilingReportsTheAccountFreeAtTheOverridesExpiry(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 60.0, 10.0);
        $this->override(['window' => 'five-hour', 'ceiling' => '50', 'until' => '2026-12-08T08:01:00Z']);
        $guard = $this->guard();

        $held = $guard->roomOf($account);
        $this->clock->sleep(60);

        self::assertSame(UsageWindow::FiveHour, $held->atCeiling);
        self::assertEquals(new DateTimeImmutable('2026-12-08T08:01:00Z'), $held->resetsAt);
        self::assertNull($guard->roomOf($account)->atCeiling);
    }

    public function testARaisedCeilingStillHoldingReportsTheConfiguredRelease(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 10.0, 96.0);
        $this->override(['window' => 'weekly', 'ceiling' => '95', 'until' => '2026-12-08T08:01:00Z']);

        $room = $this->guard()->roomOf($account);

        self::assertSame(UsageWindow::Weekly, $room->atCeiling);
        self::assertEquals(new DateTimeImmutable('2026-12-09T08:00:00Z'), $room->resetsAt);
    }

    public function testAHoldThatEndsBeforeTheOverrideKeepsItsOwnRelease(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 60.0, 10.0);
        $this->override(['window' => 'five-hour', 'ceiling' => '50', 'until' => '2026-12-08T20:00:00Z']);

        self::assertEquals(new DateTimeImmutable('2026-12-08T11:00:00Z'), $this->guard()->roomOf($account)->resetsAt);
    }

    public function testAStoredOverrideChangesStartAdmissionUntilTheExactInstantItExpires(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 92.0, 10.0);
        $guard = $this->guard();
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));

        $this->override(['window' => 'five-hour', 'ceiling' => '95', 'until' => '2026-12-08T09:00:00Z']);
        self::assertSame(StartDecision::Start, $guard->decide($account, 0));

        $this->clock->sleep(3599);
        $this->read($account, 92.0, 10.0);
        self::assertSame(StartDecision::Start, $guard->decide($account, 0));
        $this->clock->sleep(1);
        $this->read($account, 92.0, 10.0);
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));
    }

    public function testALowerOverrideRefusesAStartTheConfiguredCeilingWouldAdmit(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 60.0, 10.0);
        $this->override(['window' => 'five-hour', 'ceiling' => '50', 'until' => '2026-12-08T09:00:00Z']);

        self::assertSame(StartDecision::AtCeiling, $this->guard()->decide($account, 0));
        self::assertSame(StartDecision::Start, $this->guard()->decide(new Account(Provider::ClaudeCode, 'spare'), 0));
    }

    public function testAStoredWeeklyOverrideChangesTheRoomOfAnAccountUntilItExpires(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 10.0, 91.0);
        $guard = $this->guard();
        self::assertSame(UsageWindow::Weekly, $guard->roomOf($account)->atCeiling);

        $this->override(['window' => 'weekly', 'ceiling' => '100', 'until' => '2026-12-08T09:00:00Z']);
        self::assertNull($guard->roomOf($account)->atCeiling);

        $this->clock->sleep(3600);
        $this->read($account, 10.0, 91.0);
        self::assertSame(UsageWindow::Weekly, $guard->roomOf($account)->atCeiling);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock(new DateTimeImmutable('2026-12-08T08:00:00Z'));
        $this->readings = new ReadingsInMemory($this->clock);
        $application = new Application();
        $application->addCommand(new OverrideCeilingCommand(new DoctrineCeilingOverrides($entities), $this->clock));
        $this->command = new CommandTester($application->find('intakt:budget:override'));
    }

    /**
     * @param array<string, string> $change
     */
    private function override(array $change): void
    {
        $this->command->execute([...['account' => 'claude_code.main', 'window' => 'five-hour', 'ceiling' => '90', 'until' => '2026-12-09T00:00:00Z'], ...$change]);
    }

    private function read(Account $account, float $fiveHour, float $weekly): void
    {
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage($fiveHour, $this->clock->now()->modify('+3 hours'))));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage($weekly, $this->clock->now()->modify('+1 day'))));
    }

    // The first read lands one second before the instant and every later one on it, because a call that starts just before a boundary sees the clock move during the call.
    private function crossing(DateTimeImmutable $instant): ClockInterface
    {
        $crossing = self::createStub(ClockInterface::class);
        $reads = 0;
        $crossing->method('now')->willReturnCallback(static function () use (&$reads, $instant): DateTimeImmutable {
            return 0 === $reads++ ? $instant->modify('-1 second') : $instant;
        });

        return $crossing;
    }

    private function guard(?ClockInterface $clock = null): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $clock ?? $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], new DoctrineCeilingOverrides($this->entities));
    }

    private function flat(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->command->getDisplay());
    }

    private function rows(): int
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $count = $connection->fetchOne('SELECT COUNT(*) FROM budget_ceiling_override');
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
