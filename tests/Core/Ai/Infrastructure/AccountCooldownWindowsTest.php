<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountErrorReported;
use Intakt\Core\Ai\Infrastructure\CliPlanReset;
use Intakt\Core\Ai\Infrastructure\PoolRememberingItsSave;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// On the native clock, because the RateLimiter reads the system time itself (symfony/rate-limiter has no clock option), so a mocked moment would not match its windows.
#[CoversClass(AccountCooldownWindows::class)]
#[CoversClass(PoolRememberingItsSave::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
#[UsesClass(AccountErrorReported::class)]
#[UsesClass(CliPlanReset::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class AccountCooldownWindowsTest extends TestCase
{
    private ArrayAdapter $pool;
    private InMemoryLedger $ledger;
    private ReadingsInMemory $readings;

    public function testAnAccountThatWasNeverLimitedIsFree(): void
    {
        $cooldowns = $this->cooldowns();

        self::assertFalse($cooldowns->isCoolingDown($this->default()));
        self::assertSame(0, $cooldowns->secondsUntilAnAccountIsFree(Provider::Anthropic));
    }

    public function testALimitedAccountCoolsDownUntilTheVendorsReset(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 300);

        self::assertTrue($cooldowns->isCoolingDown($this->default()));
        self::assertEqualsWithDelta(300, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAFreeAccountHasNoInstantItIsFreeAt(): void
    {
        self::assertNull($this->cooldowns()->freeAt($this->default()));
    }

    // At a fraction of a second, because the limiter closes its window at a whole one, never before the reset; an hour ahead of the system time the limiter reads, so the window stays open.
    public function testACoolingAccountIsFreeAtTheFirstWholeSecondFromTheVendorsReset(): void
    {
        $second = new NativeClock()->now()->getTimestamp() + 3600;
        $cooldowns = $this->cooldownsAt(new MockClock(sprintf('@%d.250000', $second)));

        $cooldowns->coolDown($this->default(), 300);

        self::assertSame(sprintf('%d.000000', $second + 301), $cooldowns->freeAt($this->default())?->format('U.u'));
    }

    // The second below the cap still rounds up; at the cap the cap wins, so the window may end a fraction before the reset.
    #[TestWith([AccountCooldowns::LONGEST_SECONDS - 1])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS])]
    #[TestWith([AccountCooldowns::LONGEST_SECONDS + 1])]
    #[TestWith([PHP_INT_MAX])]
    public function testAWindowRoundedUpToAWholeSecondNeverEndsAfterTheLongestCooldown(int $resetInSeconds): void
    {
        $second = new NativeClock()->now()->getTimestamp() + 3600;
        $cooldowns = $this->cooldownsAt(new MockClock(sprintf('@%d.250000', $second)));

        $cooldowns->coolDown($this->default(), $resetInSeconds);

        $end = sprintf('%d.000000', $second + AccountCooldowns::LONGEST_SECONDS);
        self::assertSame([$end, AccountCooldowns::LONGEST_SECONDS], [$cooldowns->freeAt($this->default())?->format('U.u'), $cooldowns->secondsUntilFree($this->default())]);
    }

    public function testTheCooldownOfOneAccountLeavesTheOtherAccountOfItsVendorFree(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 300);

        self::assertFalse($cooldowns->isCoolingDown($this->team()));
        self::assertSame(0, $cooldowns->secondsUntilAnAccountIsFree(Provider::Anthropic));
    }

    public function testAnAccountOfAnotherProviderWithTheSameNameStaysFree(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 300);

        self::assertFalse($cooldowns->isCoolingDown(new Account(Provider::OpenAi, Account::DEFAULT)));
    }

    public function testEveryWorkerOnTheSharedCacheSeesTheCooldown(): void
    {
        $this->cooldowns()->coolDown($this->default(), 300);

        self::assertTrue($this->cooldowns()->isCoolingDown($this->default()));
    }

    public function testWhenEveryAccountCoolsDownTheWaitIsUntilTheFirstIsFree(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 300);
        $cooldowns->coolDown($this->team(), 120);

        self::assertEqualsWithDelta(120, $cooldowns->secondsUntilAnAccountIsFree(Provider::Anthropic), 1);
    }

    public function testALimitWithoutAResetCoolsTheAccountDownForOneMinute(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), null);

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnExhaustedAccountWithAReadingThatResetsInNSecondsCoolsDownForNSeconds(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, 3000);

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(3000, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnExhaustedAccountWhoseResetIsFurtherThanADayAwayCoolsDownForADay(): void
    {
        $this->measured(UsageWindow::Weekly, 100.0, 5 * 86400);

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(86400, $this->secondsUntilFree($this->default()), 1);
    }

    public function testTheLaterResetOfTwoExhaustedWindowsDecidesTheCooldown(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, 3000);
        $this->measured(UsageWindow::Weekly, 104.0, 7000);

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(7000, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnAccountWhoseReadingIsNotExhaustedStillCoolsDownForTheDefaultMinute(): void
    {
        $this->measured(UsageWindow::FiveHour, 99.9, 3000);

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnExhaustedReadingWhoseResetHasPassedLeavesTheDefaultMinute(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, -10);

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnExhaustedReadingWithoutAResetLeavesTheDefaultMinute(): void
    {
        $this->readings->record(new WindowReading($this->default(), UsageWindow::FiveHour, new Usage(100.0, null)));

        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAnAccountWithoutReadingsWaitingForItsPlanStillCoolsDownForTheDefaultMinute(): void
    {
        $this->cooldowns()->coolDownUntilPlanResets($this->default());

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testTheResetAClisMessageNamesDecidesTheCooldownWithoutAMeasuredOne(): void
    {
        $this->cooldownsAtNoon()->coolDownUntilPlanResets($this->default(), 'You\'ve hit your usage limit. Try again at 3:00 PM.');

        self::assertSame(['2026-11-02T15:00:00+00:00'], array_column($this->ledger->payloads(), 'until'));
    }

    // On both sides of exactly a day ahead, because from there on the cap decides and not the named reset.
    #[TestWith(['Nov 3rd, 2026 11:59 AM', '2026-11-03T11:59:00+00:00'])]
    #[TestWith(['Nov 3rd, 2026 12:00 PM', '2026-11-03T12:00:00+00:00'])]
    #[TestWith(['Nov 3rd, 2026 12:01 PM', '2026-11-03T12:00:00+00:00'])]
    #[TestWith(['Nov 9th, 2026 9:00 AM', '2026-11-03T12:00:00+00:00'])]
    public function testANamedResetFurtherThanADayAwayCoolsTheAccountDownForADay(string $named, string $until): void
    {
        $this->cooldownsAtNoon()->coolDownUntilPlanResets($this->default(), 'You\'ve hit your usage limit. Try again at '.$named.'.');

        self::assertSame([$until], array_column($this->ledger->payloads(), 'until'));
    }

    #[TestWith(['You\'ve hit your usage limit. Try again at Nov 1st, 2026 9:00 AM.'], 'a reset in the past')]
    #[TestWith(['You\'ve hit your usage limit. Try again at Nov 31st, 2026 9:00 AM.'], 'a date that cannot be read')]
    #[TestWith(['You\'ve hit your usage limit. Try again later.'], 'no date')]
    #[TestWith([null], 'no message')]
    public function testAMessageWithoutAResetAheadLeavesTheDefaultMinute(?string $message): void
    {
        $this->cooldownsAtNoon()->coolDownUntilPlanResets($this->default(), $message);

        self::assertSame(['2026-11-02T12:01:00+00:00'], array_column($this->ledger->payloads(), 'until'));
    }

    // Both ways round, so neither the later nor the earlier of the two decides, but the measured one.
    #[TestWith([3600])]
    #[TestWith([14400])]
    public function testAMeasuredResetWinsOverTheResetTheMessageNames(int $measuredInSeconds): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, $measuredInSeconds);
        $named = $this->now()->setTimezone(new DateTimeZone('UTC'))->modify('+2 hours')->format('M jS, Y g:i A');

        $this->cooldowns()->coolDownUntilPlanResets($this->default(), 'You\'ve hit your usage limit. Try again at '.$named.'.');

        self::assertEqualsWithDelta($measuredInSeconds, $this->secondsUntilFree($this->default()), 1);
    }

    public function testReadingsThatCannotBeReadLeaveTheResetTheMessageNames(): void
    {
        $unreadable = self::createStub(MeasuredUse::class);
        $unreadable->method('of')->willThrowException(new RuntimeException('The readings are unavailable.'));
        $logger = new BufferingLogger();
        $cooldowns = new AccountCooldownWindows($unreadable, $this->pool, new LockFactory(new InMemoryStore()), new MockClock('2026-11-02 12:00:00 UTC'), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());

        $cooldowns->coolDownUntilPlanResets($this->default(), 'You\'ve hit your 5-hour limit · resets 3pm (UTC)');

        self::assertSame(['2026-11-02T15:00:00+00:00'], array_column($this->ledger->payloads(), 'until'));
        self::assertSame(['The measured readings of account {account} could not be read.'], array_column($logger->cleanLogs(), 1));
    }

    public function testALimitWithoutAResetIgnoresAnExhaustedReadingAndCoolsDownForOneMinute(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, 3000);

        $this->cooldowns()->coolDown($this->default(), null);

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAResetTheProviderGaveWinsOverTheReadings(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, 3000);

        $this->cooldowns()->coolDown($this->default(), 300);

        self::assertEqualsWithDelta(300, $this->secondsUntilFree($this->default()), 1);
    }

    public function testARejectedKeyCoolsDownForOneMinuteEvenWhenItsReadingsAreExhausted(): void
    {
        $this->measured(UsageWindow::FiveHour, 100.0, 3000);

        $this->cooldowns()->coolDownRejected($this->default());

        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testARejectedKeyCoolsTheAccountDownForOneMinuteAndIsRememberedAsARejection(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->default());

        self::assertTrue($cooldowns->isRejected($this->default()));
        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
        self::assertSame(LedgerEventKind::AccountCooledDown, $this->ledger->kinds()[0]);
    }

    public function testALimitedAccountIsNotRememberedAsARejection(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 300);

        self::assertFalse($cooldowns->isRejected($this->default()));
    }

    public function testARejectionIsRememberedOnlyForItsOwnAccount(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->default());

        self::assertFalse($cooldowns->isRejected($this->team()));
        self::assertFalse($cooldowns->isRejected(new Account(Provider::OpenAi, Account::DEFAULT)));
    }

    public function testARejectedKeyWhileALimitRunsKeepsTheLimitsEndAndIsStillRememberedAsARejection(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDown($this->default(), 300);

        $cooldowns->coolDownRejected($this->default());

        self::assertTrue($cooldowns->isRejected($this->default()));
        self::assertEqualsWithDelta(300, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAProviderWhoseEveryAccountRejectedItsKeyHasEveryAccountRejected(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->default());
        $cooldowns->coolDownRejected($this->team());

        self::assertTrue($cooldowns->isEveryAccountRejected(Provider::Anthropic));
    }

    public function testAProviderWithOneAccountNotRejectedHasNotEveryAccountRejected(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->default());
        $cooldowns->coolDown($this->team(), 300);

        self::assertFalse($cooldowns->isEveryAccountRejected(Provider::Anthropic));
    }

    public function testAProviderWithoutAccountsHasNotEveryAccountRejected(): void
    {
        self::assertFalse($this->cooldowns()->isEveryAccountRejected(Provider::ClaudeCode));
    }

    public function testEveryWorkerOnTheSharedCacheSeesTheRejection(): void
    {
        $this->cooldowns()->coolDownRejected($this->default());

        self::assertTrue($this->cooldowns()->isRejected($this->default()));
    }

    public function testAResetThatIsNowOrPastLeavesTheAccountFreeAndRecordsNothing(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 0);
        $cooldowns->coolDown($this->default(), -30);

        self::assertFalse($cooldowns->isCoolingDown($this->default()));
        self::assertSame(0, $this->ledger->count());
    }

    public function testAHugeResetIsCappedAtOneDay(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), PHP_INT_MAX);

        self::assertEqualsWithDelta(86400, $this->secondsUntilFree($this->default()), 1);
    }

    public function testACooldownIsRecordedInTheLedgerWithItsAccountAndEnd(): void
    {
        $this->cooldowns()->coolDown($this->team(), 300);

        self::assertSame([LedgerEventKind::AccountCooledDown], $this->ledger->kinds());
        $payload = $this->ledger->payloads()[0];
        self::assertSame('anthropic.team', $payload['account']);
        self::assertIsString($payload['until']);
    }

    // Decision 73 of #2860: the limiter dates its windows by the system time, so a clock set to a past date must not make a saved window read as refused.
    public function testACooldownUnderAClockAtAPastDateIsRecordedAndLogsNoWarning(): void
    {
        $logger = new BufferingLogger();
        $cooldowns = new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), new MockClock('2026-11-02 12:00:00.000 UTC'), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());

        $cooldowns->coolDown($this->default(), 300);

        self::assertSame([LedgerEventKind::AccountCooledDown], $this->ledger->kinds());
        self::assertSame('2026-11-02T12:05:00+00:00', $this->ledger->payloads()[0]['until']);
        self::assertSame([], $logger->cleanLogs());
    }

    public function testASecondLimitWhileTheAccountCoolsDownKeepsTheFirstCooldownAndRecordsNothing(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), 120);
        $cooldowns->coolDown($this->default(), 600);

        self::assertEqualsWithDelta(120, $this->secondsUntilFree($this->default()), 1);
        self::assertCount(1, $this->ledger->kinds());
    }

    public function testACooldownTheLedgerRefusesIsLoggedAndStillHolds(): void
    {
        $logger = new BufferingLogger();
        $cooldowns = new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), new NativeClock(), new InMemoryLedger(accepted: 0), $logger, StoredSerializerFactory::create(), $this->accounts());

        $cooldowns->coolDown($this->default(), 300);

        self::assertTrue($cooldowns->isCoolingDown($this->default()));
        /** @var list<array{0: string, 1: string}> $logs */
        $logs = $logger->cleanLogs();
        self::assertSame('error', $logs[0][0]);
    }

    // Forced order (decision 67 of #2860): the first worker's save is refused and a second worker cools the account for 60 s before the first learns its save was refused, so only the other worker's window is kept and recorded.
    public function testARefusedSaveFollowedByAnotherWorkersCooldownRecordsOnlyTheOtherCooldownAndIsLogged(): void
    {
        $pool = new RefusingASaveAfterAStep();
        $logger = new BufferingLogger();
        $other = new AccountCooldownWindows($this->readings, $pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $first = new AccountCooldownWindows($this->readings, $pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());
        $pool->step = fn () => $other->coolDown($this->default(), 60);

        $first->coolDown($this->default(), 120);

        self::assertSame([LedgerEventKind::AccountCooledDown], $this->ledger->kinds());
        $until = $this->ledger->payloads()[0]['until'];
        self::assertIsString($until);
        $end = DateTimeImmutable::createFromFormat(DATE_ATOM, $until, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $end);
        self::assertEqualsWithDelta(60, $end->getTimestamp() - new NativeClock()->now()->getTimestamp(), 1);
        self::assertEqualsWithDelta(60, $other->secondsUntilFree($this->default()), 1);
        self::assertContains('The cooldown of account {account} could not be saved.', array_column($logger->cleanLogs(), 1));
    }

    // Forced order (decision 77 of #2860): the first worker's save is refused while a second worker saves a window with the same end, so only the cache's own result can tell the two apart.
    public function testARefusedSaveBesideAnotherWorkersWindowWithTheSameEndRecordsOneCooldownAndIsLoggedOnce(): void
    {
        $pool = new RefusingASaveAfterAStep();
        $logger = new BufferingLogger();
        $other = new AccountCooldownWindows($this->readings, $pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $first = new AccountCooldownWindows($this->readings, $pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());
        $pool->step = fn () => $other->coolDown($this->default(), 120);

        $first->coolDown($this->default(), 120);

        self::assertSame([LedgerEventKind::AccountCooledDown], $this->ledger->kinds());
        self::assertEqualsWithDelta(120, $other->secondsUntilFree($this->default()), 1);
        self::assertSame(['The cooldown of account {account} could not be saved.'], array_column($logger->cleanLogs(), 1));
    }

    public function testARejectionIsReportedToTheOwnerWithItsAccount(): void
    {
        $this->cooldowns()->coolDownRejected($this->team());

        self::assertSame([LedgerEventKind::AccountCooledDown, LedgerEventKind::AccountErrorReported], $this->ledger->kinds());
        $payload = $this->ledger->payloads()[1];
        self::assertSame('anthropic.team', $payload['account']);
        self::assertIsString($payload['reported_at']);
    }

    public function testALimitIsNoAccountErrorAndIsNotReported(): void
    {
        $this->cooldowns()->coolDown($this->team(), 300);

        self::assertNotContains(LedgerEventKind::AccountErrorReported, $this->ledger->kinds());
    }

    public function testTheSameAccountErrorOnAnotherWorkerIsNotReportedAgain(): void
    {
        $this->cooldowns()->coolDownRejected($this->team());

        $this->cooldowns()->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
    }

    public function testAnAccountErrorOfAnotherAccountIsReportedOnItsOwn(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->team());
        $cooldowns->coolDownRejected($this->default());

        self::assertSame(['anthropic.team', 'anthropic.default'], array_column($this->reports(), 'account'));
    }

    public function testAnAnswerToACallSentBeforeTheReportKeepsTheErrorReported(): void
    {
        $cooldowns = $this->cooldowns();
        $sentAt = new NativeClock()->now()->modify('-1 second');
        $cooldowns->coolDownRejected($this->team());

        $cooldowns->answered($this->team(), $sentAt);
        $cooldowns->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
    }

    public function testAnAnswerToACallSentAfterTheReportLetsTheNextErrorBeReported(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDownRejected($this->team());

        $cooldowns->answered($this->team(), new NativeClock()->now()->modify('+1 second'));
        $cooldowns->coolDownRejected($this->team());

        self::assertCount(2, $this->reports());
    }

    public function testAnAnswerToACallSentAtTheMomentOfTheReportKeepsTheErrorReported(): void
    {
        $clock = new MockClock();
        $cooldowns = new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), $clock, $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $cooldowns->coolDownRejected($this->team());

        $cooldowns->answered($this->team(), $clock->now());
        $cooldowns->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
    }

    public function testAnAnswerOfAnotherAccountKeepsTheErrorReported(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDownRejected($this->team());

        $cooldowns->answered($this->default(), new NativeClock()->now()->modify('+1 second'));
        $cooldowns->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
    }

    public function testAnAccountErrorAnotherWorkerIsReportingRightNowIsLeftToIt(): void
    {
        $store = new InMemoryStore();
        $reporting = new LockFactory($store)->createLock('account-cooldown-reported-anthropic.team');
        $reporting->acquire();
        $cooldowns = new AccountCooldownWindows($this->readings, $this->pool, new LockFactory($store), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());

        $cooldowns->coolDownRejected($this->team());

        self::assertSame([], $this->reports());
        self::assertTrue($cooldowns->isRejected($this->team()));
    }

    // The error comes from another worker while this one still holds the lock it cleared the report under, so that worker finds the lock busy.
    public function testAnAccountErrorWhileTheReportIsClearedIsReportedOnceTheLockIsReleased(): void
    {
        $pool = new SteppingInAfterDeleting('account-cooldown-reported-anthropic.team');
        $store = new InMemoryStore();
        $cooldowns = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $otherWorker = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $cooldowns->coolDownRejected($this->team());
        $pool->step = fn () => $otherWorker->coolDownRejected($this->team());

        $cooldowns->answered($this->team(), new NativeClock()->now()->modify('+1 second'));

        self::assertCount(2, $this->reports());
    }

    // The error comes from another worker while this one holds the lock it reports the same error under, so that worker finds the lock busy.
    public function testTheSameAccountErrorWhileAnotherWorkerReportsItIsNotReportedAgainOnceTheLockIsReleased(): void
    {
        $pool = new SteppingInAfterDeleting('account-cooldown-pending-anthropic.team');
        $store = new InMemoryStore();
        $cooldowns = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $otherWorker = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $pool->step = fn () => $otherWorker->coolDownRejected($this->team());

        $cooldowns->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
        self::assertFalse($pool->hasItem('account-cooldown-pending-anthropic.team'));
    }

    // The other worker reports the same error between this worker's look at the pending item and its lock, and an answer to a later call clears that report, so this worker must find nothing pending under the lock.
    public function testAWorkerThatReadThePendingItemBeforeTheLockDoesNotReportTheSameErrorAgain(): void
    {
        $pool = new SteppingInAfterReading('account-cooldown-pending-anthropic.team');
        $store = new InMemoryStore();
        $clock = new MockClock('2026-11-04T12:00:00Z');
        $cooldowns = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), $clock, $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $otherWorker = new AccountCooldownWindows($this->readings, $pool, new LockFactory($store), $clock, $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
        $pool->step = function () use ($otherWorker, $clock): void {
            $otherWorker->coolDownRejected($this->team());
            $clock->sleep(1);
            $otherWorker->answered($this->team(), $clock->now());
        };

        $cooldowns->coolDownRejected($this->team());

        self::assertCount(1, $this->reports());
    }

    public function testAReportTheLedgerRefusesIsLoggedAndMadeAgainOnTheNextError(): void
    {
        $logger = new BufferingLogger();
        $ledger = new InMemoryLedger(accepted: 1);
        $cooldowns = new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), new NativeClock(), $ledger, $logger, StoredSerializerFactory::create(), $this->accounts());
        $cooldowns->coolDownRejected($this->team());

        $cooldowns->coolDownRejected($this->team());

        /** @var list<array{0: string, 1: string}> $logs */
        $logs = $logger->cleanLogs();
        self::assertSame([['error', 'An account error was not reported.'], ['error', 'An account error was not reported.']], array_map(static fn (array $log): array => [$log[0], $log[1]], $logs));
    }

    public function testAProviderWithoutAccountsHasNothingToWaitFor(): void
    {
        self::assertSame(0, $this->cooldowns()->secondsUntilAnAccountIsFree(Provider::ClaudeCode));
    }

    public function testAnAccountCooledForAProvidersLimitReadsAsLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertTrue($cooldowns->isLimited($this->default(), $this->now()));
        self::assertEqualsWithDelta(300, $this->secondsUntilFree($this->default()), 1);
    }

    // A wait read a second before the limit was saved could not have seen its window, so the limit never explains that wait.
    public function testALimitSavedAfterTheWaitWasReadDoesNotReadAsLimitedForThatRead(): void
    {
        $cooldowns = $this->cooldowns();
        $readAt = $this->now()->modify('-1 second');

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertSame([true, false], [$cooldowns->isCoolingDown($this->default()), $cooldowns->isLimited($this->default(), $readAt)]);
    }

    // Forced order: the writer reads the clock, a wait read then finds the account free, and only then is the window saved; a mark stamped with the writer's first clock read would claim the limit for that read.
    public function testALimitWhoseSaveReturnsAfterAWaitReadDoesNotReadAsLimitedForThatRead(): void
    {
        $clock = new ClockWithAStepAfterARead(new MockClock());
        $cooldowns = $this->cooldownsAt($clock);
        $readAt = null;
        $wait = null;
        $clock->runAfterTheNextRead(function () use ($clock, $cooldowns, &$readAt, &$wait): void {
            $readAt = $clock->now();
            $wait = $cooldowns->secondsUntilFree($this->default());
            $clock->sleep(1);
        });

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertInstanceOf(DateTimeImmutable::class, $readAt);
        self::assertSame([0, true, false], [$wait, $cooldowns->isCoolingDown($this->default()), $cooldowns->isLimited($this->default(), $readAt)]);
    }

    public function testAnAccountWaitingForItsPlansResetReadsAsLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownUntilPlanResets($this->default());

        self::assertTrue($cooldowns->isLimited($this->default(), $this->now()));
    }

    public function testAnAccountCooledForAFailureDoesNotReadAsLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), null);

        self::assertTrue($cooldowns->isCoolingDown($this->default()));
        self::assertFalse($cooldowns->isLimited($this->default(), $this->now()));
    }

    public function testAFreeAccountDoesNotReadAsLimited(): void
    {
        self::assertFalse($this->cooldowns()->isLimited($this->default(), $this->now()));
    }

    public function testARejectedKeyDoesNotReadAsLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownRejected($this->default());

        self::assertFalse($cooldowns->isLimited($this->default(), $this->now()));
    }

    public function testAKeyRejectedWhileALimitRunsNoLongerReadsAsLimited(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDownLimited($this->default(), 300);

        $cooldowns->coolDownRejected($this->default());

        self::assertFalse($cooldowns->isLimited($this->default(), $this->now()));
    }

    public function testALimitRefusedBesideARunningFailureWindowDoesNotReadAsLimited(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDown($this->default(), null);

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertFalse($cooldowns->isLimited($this->default(), $this->now()));
        self::assertEqualsWithDelta(60, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAFailureWhileALimitRunsKeepsTheLimitsEndButNoLongerReadsAsLimited(): void
    {
        $cooldowns = $this->cooldowns();
        $cooldowns->coolDownLimited($this->default(), 300);

        $cooldowns->coolDown($this->default(), null);

        self::assertFalse($cooldowns->isLimited($this->default(), $this->now()));
        self::assertEqualsWithDelta(300, $this->secondsUntilFree($this->default()), 1);
    }

    public function testAProviderWhoseEveryAccountIsLimitedReadsAsEveryAccountLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownLimited($this->default(), 300);
        $cooldowns->coolDownLimited($this->team(), 300);

        self::assertTrue($cooldowns->isEveryAccountLimited(Provider::Anthropic, $this->now()));
    }

    public function testAProviderWhoseEveryAccountFailedDoesNotReadAsEveryAccountLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDown($this->default(), null);
        $cooldowns->coolDown($this->team(), null);

        self::assertFalse($cooldowns->isEveryAccountLimited(Provider::Anthropic, $this->now()));
    }

    public function testAProviderWithOneLimitedAndOneFailedAccountDoesNotReadAsEveryAccountLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownLimited($this->default(), 300);
        $cooldowns->coolDown($this->team(), null);

        self::assertFalse($cooldowns->isEveryAccountLimited(Provider::Anthropic, $this->now()));
    }

    public function testAProviderWithOneLimitedAndOneFreeAccountDoesNotReadAsEveryAccountLimited(): void
    {
        $cooldowns = $this->cooldowns();

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertFalse($cooldowns->isEveryAccountLimited(Provider::Anthropic, $this->now()));
    }

    public function testAProviderWithoutAccountsDoesNotReadAsEveryAccountLimited(): void
    {
        self::assertFalse($this->cooldowns()->isEveryAccountLimited(Provider::ClaudeCode, $this->now()));
    }

    // Forced order: the cache saves the window and refuses only the limit mark, so the window stays and the cause is unknown.
    public function testALimitMarkTheCacheRefusesKeepsTheWindowReadsAsNotLimitedAndIsLogged(): void
    {
        $logger = new BufferingLogger();
        $cooldowns = new AccountCooldownWindows($this->readings, new RefusingTheLimitMark(), new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertSame([true, false], [$cooldowns->isCoolingDown($this->default()), $cooldowns->isLimited($this->default(), $this->now())]);
        self::assertSame([LedgerEventKind::AccountCooledDown], $this->ledger->kinds());
        self::assertSame(['The limit mark of account {account} could not be saved.'], array_column($logger->cleanLogs(), 1));
    }

    // Forced order: the cache refuses to delete the mark of the limit that runs, so only its overwrite can end it.
    public function testAFailureWhileALimitRunsWhoseMarkTheCacheRefusesToDeleteNoLongerReadsAsLimited(): void
    {
        $pool = new PoolRefusingWrites();
        $cooldowns = $this->cooldownsOn($pool, new NullLogger());
        $cooldowns->coolDownLimited($this->default(), 300);
        $pool->refuseDeletionsOf('-limited-');

        $cooldowns->coolDown($this->default(), null);

        self::assertSame([true, false], [$cooldowns->isCoolingDown($this->default()), $cooldowns->isLimited($this->default(), $this->now())]);
    }

    // Forced order: the cache refuses the rejection's marker, so the rejection must still end the limit's mark on its own.
    public function testAKeyRejectedWhileALimitRunsWhoseRejectionMarkerTheCacheRefusesNoLongerReadsAsLimited(): void
    {
        $pool = new PoolRefusingWrites();
        $cooldowns = $this->cooldownsOn($pool, new NullLogger());
        $cooldowns->coolDownLimited($this->default(), 300);
        $pool->refuseSavesOf('-rejected-');

        $cooldowns->coolDownRejected($this->default());

        self::assertSame([true, false, false], [$cooldowns->isCoolingDown($this->default()), $cooldowns->isRejected($this->default()), $cooldowns->isLimited($this->default(), $this->now())]);
    }

    // Forced order: the cache refuses every write of the limit mark, so only the unsure mark under its own key can end it.
    public function testAFailureWhileALimitRunsWhoseMarkTheCacheRefusesToDeleteOrOverwriteNoLongerReadsAsLimited(): void
    {
        $pool = new PoolRefusingWrites();
        $logger = new BufferingLogger();
        $cooldowns = $this->cooldownsOn($pool, $logger);
        $cooldowns->coolDownLimited($this->default(), 300);
        $pool->refuseSavesOf('-limited-');
        $pool->refuseDeletionsOf('-limited-');

        $cooldowns->coolDown($this->default(), null);

        self::assertSame([true, false, []], [$cooldowns->isCoolingDown($this->default()), $cooldowns->isLimited($this->default(), $this->now()), $logger->cleanLogs()]);
    }

    // Forced order: the cache refuses to delete the limit mark, so the failure leaves an unsure mark that outlives its window; everything else is cleared as if the window had ended, and the next limit's new window must delete the unsure mark again.
    public function testALimitAfterAnUnsureMarkOutlivedItsWindowReadsAsLimitedAgain(): void
    {
        $pool = new PoolRefusingWrites();
        $cooldowns = $this->cooldownsOn($pool, new NullLogger());
        $pool->refuseDeletionsOf('-limited-');
        $cooldowns->coolDown($this->default(), null);
        $pool->deleteItems(array_values(array_filter(array_keys($pool->getValues()), static fn (string $key): bool => !str_contains($key, '-unsure-'))));

        $cooldowns->coolDownLimited($this->default(), 300);

        self::assertTrue($cooldowns->isLimited($this->default(), $this->now()));
    }

    // Forced order: the cache refuses both the deletion of the limit mark and the unsure mark, which is the one case left, so it is logged as an error.
    public function testALimitMarkTheCacheRefusesToEndAfterAFailureIsLoggedAsAnError(): void
    {
        $pool = new PoolRefusingWrites();
        $logger = new BufferingLogger();
        $cooldowns = $this->cooldownsOn($pool, $logger);
        $cooldowns->coolDownLimited($this->default(), 300);
        $pool->refuseDeletionsOf('-limited-');
        $pool->refuseSavesOf('-unsure-');

        $cooldowns->coolDown($this->default(), null);

        $logs = $logger->cleanLogs();
        self::assertSame([['error'], ['The limit mark of account {account} could not be dropped.']], [array_column($logs, 0), array_column($logs, 1)]);
    }

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->ledger = new InMemoryLedger();
        $this->readings = new ReadingsInMemory(new NativeClock());
    }

    private function measured(UsageWindow $window, float $usedPercent, int $resetInSeconds): void
    {
        $resetsAt = new NativeClock()->now()->modify(sprintf('%+d seconds', $resetInSeconds));
        $outcome = $this->readings->record(new WindowReading($this->default(), $window, new Usage($usedPercent, $resetsAt)));

        self::assertSame(ReadingOutcome::Recorded, $outcome);
    }

    // Alone on its provider, so the provider's wait is the account's own.
    private function secondsUntilFree(Account $account): int
    {
        return new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [$account->name]])
            ->secondsUntilAnAccountIsFree(Provider::Anthropic);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reports(): array
    {
        $kinds = $this->ledger->kinds();

        return array_values(array_filter($this->ledger->payloads(), static fn (int $index): bool => LedgerEventKind::AccountErrorReported === $kinds[$index], ARRAY_FILTER_USE_KEY));
    }

    private function cooldowns(): AccountCooldownWindows
    {
        return $this->cooldownsAt(new NativeClock());
    }

    // A fixed clock, so a named date is ahead whatever day the test runs; the end is read from the ledger, because the limiter dates its windows by the system time.
    private function cooldownsAtNoon(): AccountCooldownWindows
    {
        return $this->cooldownsAt(new MockClock('2026-11-02 12:00:00 UTC'));
    }

    // The instant a wait would be read after everything a test did, on the store's own clock.
    private function now(): DateTimeImmutable
    {
        return new NativeClock()->now();
    }

    private function cooldownsOn(PoolRefusingWrites $pool, LoggerInterface $logger): AccountCooldownWindows
    {
        return new AccountCooldownWindows($this->readings, $pool, new LockFactory(new InMemoryStore()), new NativeClock(), $this->ledger, $logger, StoredSerializerFactory::create(), $this->accounts());
    }

    private function cooldownsAt(ClockInterface $clock): AccountCooldownWindows
    {
        return new AccountCooldownWindows($this->readings, $this->pool, new LockFactory(new InMemoryStore()), $clock, $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $this->accounts());
    }

    /**
     * @return array<string, list<string>>
     */
    private function accounts(): array
    {
        return [Provider::Anthropic->value => [Account::DEFAULT, 'team'], Provider::OpenAi->value => [Account::DEFAULT]];
    }

    private function default(): Account
    {
        return new Account(Provider::Anthropic, Account::DEFAULT);
    }

    private function team(): Account
    {
        return new Account(Provider::Anthropic, 'team');
    }
}
