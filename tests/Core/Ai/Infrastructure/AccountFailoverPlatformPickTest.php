<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountPicked;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Core\Budget\Infrastructure\PickedLeftOut;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadDefaults;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;

// Recorded readings drive each start, so the recorded pick is the one measured room gives.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(CoolingAccounts::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(LedgerAccountPicks::class)]
#[UsesClass(AccountPicked::class)]
#[UsesClass(PickedLeftOut::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PayloadDefaults::class)]
#[UsesClass(AppendResult::class)]
final class AccountFailoverPlatformPickTest extends TestCase
{
    use AssertsLoggedErrors;

    private MockClock $clock;
    private ReadingsInMemory $readings;
    private PicksInMemory $picks;
    private HoldsInMemory $holds;

    public function testAFreeCallRecordsTheAccountItPickedAndTheLeftOutAccountWithItsCauseAndReset(): void
    {
        $this->weekly(Account::DEFAULT, 95.0, '+2 days');
        $this->weekly('team', 20.0, '+2 days');

        $this->platform(new NoCooldowns())->invoke('big', 'Review.');

        self::assertEquals([new AccountPick(
            Provider::ClaudeCode,
            $this->account('team'),
            [new LeftOutAccount($this->account(Account::DEFAULT), LeftOutCause::AtWeeklyCeiling, $this->at('+2 days'))],
            $this->clock->now(),
        )], $this->picks->recorded);
    }

    public function testWithEveryAccountAtACeilingNoCallStartsAndTheRowNamesEachAccountsReset(): void
    {
        $this->weekly(Account::DEFAULT, 95.0, '+2 days');
        $this->weekly('team', 95.0, '+3 hours');

        try {
            $this->platform(new NoCooldowns())->invoke('big', 'Review.');
            self::fail('A call started though every account is at a ceiling.');
        } catch (EveryAccountCoolingDown) {
        }

        self::assertEquals([new AccountPick(Provider::ClaudeCode, null, [
            new LeftOutAccount($this->account(Account::DEFAULT), LeftOutCause::AtWeeklyCeiling, $this->at('+2 days')),
            new LeftOutAccount($this->account('team'), LeftOutCause::AtWeeklyCeiling, $this->at('+3 hours')),
        ], $this->clock->now())], $this->picks->recorded);
    }

    public function testAnAccountDroppedForItsCooldownIsRecordedAsCoolingDownUntilTheCooldownEnds(): void
    {
        $this->platform($this->teamCoolingFor(60))->invoke('big', 'Review.');

        self::assertEquals([new LeftOutAccount($this->account('team'), LeftOutCause::CoolingDown, $this->at('+60 seconds'))], $this->picks->latestOf(Provider::ClaudeCode)?->leftOut);
    }

    public function testAnAccountCoolingDownSixtySecondsUnderAWeeklyCeilingResettingInThreeHoursIsRecordedAtTheCeilingWithTheThreeHourReset(): void
    {
        $this->weekly('team', 95.0, '+3 hours');

        $this->platform($this->teamCoolingFor(60))->invoke('big', 'Review.');

        self::assertEquals([new LeftOutAccount($this->account('team'), LeftOutCause::AtWeeklyCeiling, $this->at('+3 hours'))], $this->picks->latestOf(Provider::ClaudeCode)?->leftOut);
    }

    public function testACoolingAccountAtACeilingWithNoNamedResetIsRecordedAtTheCeilingUntilTheWindowsLengthHasPassed(): void
    {
        $this->readings->record(new WindowReading($this->account('team'), UsageWindow::Weekly, new Usage(95.0, null)));

        $this->platform($this->teamCoolingFor(60))->invoke('big', 'Review.');

        self::assertEquals([new LeftOutAccount($this->account('team'), LeftOutCause::AtWeeklyCeiling, $this->at('+7 days'))], $this->picks->latestOf(Provider::ClaudeCode)?->leftOut);
    }

    public function testACoolingAccountWithAStoredHoldBehindALaterWeeklyCeilingIsRecordedAtTheCeilingWithItsReset(): void
    {
        $this->weekly('team', 95.0, '+3 hours');
        $this->holds->coolDown($this->account('team'), $this->at('+2 minutes'));

        $this->platform($this->teamCoolingFor(60))->invoke('big', 'Review.');

        self::assertEquals([new LeftOutAccount($this->account('team'), LeftOutCause::AtWeeklyCeiling, $this->at('+3 hours'))], $this->picks->latestOf(Provider::ClaudeCode)?->leftOut);
    }

    public function testACooldownThatOutlastsTheCeilingStaysRecordedAsCoolingDown(): void
    {
        $this->weekly('team', 95.0, '+30 seconds');

        $this->platform($this->teamCoolingFor(60))->invoke('big', 'Review.');

        self::assertEquals([new LeftOutAccount($this->account('team'), LeftOutCause::CoolingDown, $this->at('+60 seconds'))], $this->picks->latestOf(Provider::ClaudeCode)?->leftOut);
    }

    public function testATierSelectionReadThatFindsAnAccountFreeRecordsNoPickBecauseTheCallRecordsIt(): void
    {
        $this->weekly(Account::DEFAULT, 95.0, '+2 days');

        $this->platform(new NoCooldowns())->secondsUntilStart('big');

        self::assertSame([], $this->picks->recorded);
    }

    public function testATierSelectionReadThatFindsNoAccountRecordsTheRefusedStartWithEachAccountsReset(): void
    {
        $this->weekly(Account::DEFAULT, 95.0, '+2 days');
        $this->weekly('team', 95.0, '+3 hours');

        self::assertSame(3 * 3600, $this->platform(new NoCooldowns())->secondsUntilStart('big'));

        self::assertEquals([new AccountPick(Provider::ClaudeCode, null, [
            new LeftOutAccount($this->account(Account::DEFAULT), LeftOutCause::AtWeeklyCeiling, $this->at('+2 days')),
            new LeftOutAccount($this->account('team'), LeftOutCause::AtWeeklyCeiling, $this->at('+3 hours')),
        ], $this->clock->now())], $this->picks->recorded);
    }

    // A vendor reads the wait after a started call failed, when no start is refused, so the plain read records nothing.
    public function testAWaitReadAfterAStartedCallRecordsNoPickEvenWhenNoAccountIsFree(): void
    {
        $this->weekly(Account::DEFAULT, 95.0, '+2 days');
        $this->weekly('team', 95.0, '+3 hours');

        self::assertSame(3 * 3600, $this->platform(new NoCooldowns())->secondsUntilFree('big'));

        self::assertSame([], $this->picks->recorded);
    }

    public function testAFailedAppendIsLoggedAndTheCallStillStarts(): void
    {
        $picks = new LedgerAccountPicks(new InMemoryLedger(0), new LedgerPayloads(StoredSerializerFactory::create()), StoredSerializerFactory::create(), new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')));

        $answer = $this->platformRankedBy(new NoCooldowns(), $this->ranking($picks))->invoke('big', 'Review.')->asText();

        self::assertSame(Account::DEFAULT, $answer);
        self::assertLoggedError('error', 'An account pick of provider claude_code was not recorded.');
    }

    public function testTheRecordedResetMatchesTheWaitOfATierSelectionReadWhenTheRankingMovesAfterTheRecord(): void
    {
        $ranking = new ResetMovingRanking($this->at('+3 hours'), $this->at('+5 hours'));

        $wait = $this->platformRankedBy($this->everyAccountCoolingFor(60), $ranking)->secondsUntilStart('big');

        self::assertSame(3 * 3600, $wait);
        self::assertEquals($this->at(sprintf('+%d seconds', $wait)), $ranking->recorded?->leftOut[0]->resetsAt);
    }

    public function testTheRecordedResetMatchesTheWaitOfARefusedCallWhenTheRankingMovesAfterTheRecord(): void
    {
        $ranking = new ResetMovingRanking($this->at('+3 hours'), $this->at('+5 hours'));

        try {
            $this->platformRankedBy($this->everyAccountCoolingFor(60), $ranking)->invoke('big', 'Review.');
            self::fail('A call started though every account is cooling down at a ceiling.');
        } catch (EveryAccountCoolingDown $refused) {
            self::assertSame(3 * 3600, $refused->secondsUntilAnAccountIsFree);
            self::assertEquals($this->at(sprintf('+%d seconds', $refused->secondsUntilAnAccountIsFree)), $ranking->recorded?->leftOut[0]->resetsAt);
        }
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
        $this->holds = new HoldsInMemory($this->clock);
    }

    private function weekly(string $name, float $percent, string $resetsIn): void
    {
        $this->readings->record(new WindowReading($this->account($name), UsageWindow::Weekly, new Usage($percent, $this->at($resetsIn))));
    }

    private function platform(AccountCooldowns $cooldowns): AccountFailoverPlatform
    {
        return $this->platformRankedBy($cooldowns, $this->ranking($this->picks));
    }

    private function ranking(AccountPicks $picks): MeasuredRoomRanking
    {
        return new MeasuredRoomRanking($this->holds, new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $picks, $this->clock);
    }

    private function platformRankedBy(AccountCooldowns $cooldowns, AccountRanking $ranking): AccountFailoverPlatform
    {
        return new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => $this->answering(Account::DEFAULT), 'team' => $this->answering('team')], $cooldowns, $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, $this->picks);
    }

    private function answering(string $name): PlatformInterface
    {
        return MockPlatformFactory::createPlatform($name);
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function at(string $from): DateTimeImmutable
    {
        return $this->clock->now()->modify($from);
    }

    private function teamCoolingFor(int $seconds): AccountCooldowns
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(fn (Account $account): ?DateTimeImmutable => 'team' === $account->name && 0 < $seconds ? $this->at(sprintf('+%d seconds', $seconds)) : null);

        return $cooldowns;
    }

    private function everyAccountCoolingFor(int $seconds): AccountCooldowns
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(fn (): DateTimeImmutable => $this->at(sprintf('+%d seconds', $seconds)));

        return $cooldowns;
    }
}
