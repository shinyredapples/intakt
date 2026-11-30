<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Budget\Contract\AccountPick;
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
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(EnvironmentAccountLogins::class)]
#[CoversClass(AccountLogin::class)]
#[UsesClass(Account::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(EveryKeyRejected::class)]
#[UsesClass(NoAccountEnabled::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(MeasuredRoomRanking::class)]
final class EnvironmentAccountLoginsTest extends TestCase
{
    private const array TOKENS = ['default' => 'PLANT-first', 'team' => 'PLANT-second'];

    private MockClock $clock;
    private AccountWindowsOnAClock $cooldowns;
    private ReadingsInMemory $readings;
    private PicksInMemory $picks;
    private bool $isRejected = false;

    public function testTheFirstFreeAccountInTheOwnersOrderIsTaken(): void
    {
        $login = $this->login();

        self::assertSame(['claude_code.default', 'PLANT-first'], [$login->account->key(), $login->token()]);
    }

    public function testAnAccountThatCoolsDownIsPassedOverWithItsToken(): void
    {
        $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, 'default'), 60);

        $login = $this->login();

        self::assertSame(['claude_code.team', 'PLANT-second'], [$login->account->key(), $login->token()]);
    }

    public function testEveryAccountCoolingDownGivesNoLogin(): void
    {
        $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, 'default'), 60);
        $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, 'team'), 90);

        $this->expectException(EveryAccountCoolingDown::class);

        $this->login();
    }

    public function testAnAccountAtItsMeasuredCeilingIsPassedOverAndThePickIsRecorded(): void
    {
        $this->atItsCeilingFor('default', 5);

        self::assertSame('PLANT-second', $this->login()->token());
        self::assertSame(['claude_code.team', 'claude_code.default'], [$this->picks->recorded[0]->picked?->key(), $this->picks->recorded[0]->leftOut[0]->account->key()]);
    }

    public function testAnAccountThatCoolsDownBesideOneAtItsCeilingGivesNoLoginUntilTheFirstCanStart(): void
    {
        $this->atItsCeilingFor('default', 5);
        $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, 'team'), 90);

        try {
            $this->login();
            self::fail('A login was given though no account can start.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertSame(90, $out->secondsUntilAnAccountIsFree);
        }
        self::assertCount(2, $this->picks->recorded[0]->leftOut);
    }

    public function testEveryAccountAtItsCeilingWaitsForTheFirstReset(): void
    {
        $this->atItsCeilingFor('default', 5);
        $this->atItsCeilingFor('team', 3);

        try {
            $this->login();
            self::fail('A login was given though every account is at its ceiling.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertSame(10800, $out->secondsUntilAnAccountIsFree);
        }
    }

    public function testEveryRejectedKeyIsNothingToWaitFor(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn(60);
        $cooldowns->method('isRejected')->willReturn(true);

        try {
            $this->login($cooldowns);
            self::fail('A login was given though every key was rejected.');
        } catch (EveryKeyRejected) {
            self::assertSame([], $this->picks->recorded);
        }
    }

    public function testTheRejectedKeyOfTheOnlyUsableLoginIsNothingToWaitFor(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback(static fn (Account $account): int => 'team' === $account->name ? 60 : 0);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'team' === $account->name);
        $cooldowns->method('isEveryAccountRejected')->willReturn(false);

        try {
            $this->logins($cooldowns, ['default' => ' ', 'team' => 'PLANT-second'])->claudeCode();
            self::fail('A login was given though the key of the only usable one was rejected.');
        } catch (EveryKeyRejected) {
            self::assertSame([], $this->picks->recorded);
        }
    }

    public function testARejectedKeyBesideALimitedAccountIsWaitedFor(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn(60);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        self::assertSame(60, $this->waitOf($this->logins($cooldowns)));
    }

    public function testNoEnabledAccountIsNothingToWaitFor(): void
    {
        try {
            $this->logins(tokens: [])->claudeCode();
            self::fail('A login was given though no account is enabled.');
        } catch (NoAccountEnabled) {
            self::assertSame([], $this->picks->recorded);
        }
    }

    public function testAnAccountWhoseVariableIsEmptyGivesNoLogin(): void
    {
        self::assertSame('PLANT-second', $this->logins(tokens: ['default' => ' ', 'team' => 'PLANT-second'])->claudeCode()->token());
    }

    // Cooled while the pick is recorded, because another worker's limit can land between the decision and the login.
    public function testAnAccountThatCoolsDownAfterTheDecisionIsPassedOver(): void
    {
        $ranking = $this->rankingThatCoolsDown(['default' => 60]);

        self::assertSame('claude_code.team', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testEveryAccountThatCoolsDownAfterTheDecisionGivesNoLoginUntilTheFirstIsFree(): void
    {
        $ranking = $this->rankingThatCoolsDown(['default' => 90, 'team' => 60]);

        self::assertSame(60, $this->waitOf($this->logins(ranking: $ranking)));
    }

    public function testEveryKeyRejectedWhileThePickIsRecordedIsNothingToWaitFor(): void
    {
        $logins = $this->loginsRejectedWhileThePickIsRecorded(secondsBefore: 0);

        $this->expectException(EveryKeyRejected::class);

        $logins->claudeCode();
    }

    public function testEveryKeyRejectedWhileThePickOfCoolingAccountsIsRecordedIsNothingToWaitFor(): void
    {
        $logins = $this->loginsRejectedWhileThePickIsRecorded(secondsBefore: 60);

        $this->expectException(EveryKeyRejected::class);

        $logins->claudeCode();
    }

    public function testAWeeklyResetFurtherThanADayAwayIsTheWait(): void
    {
        $this->atItsWeeklyCeilingUntil('default', '+2 days');
        $this->atItsWeeklyCeilingUntil('team', '+3 days');

        self::assertSame(172800, $this->waitOf($this->logins()));
    }

    public function testAResetAFractionOfASecondLaterIsWaitedForInFull(): void
    {
        $this->atItsWeeklyCeilingUntil('default', '+90 seconds +1 microsecond');
        $this->atItsWeeklyCeilingUntil('team', '+3 days');

        self::assertSame(91, $this->waitOf($this->logins()));
    }

    public function testAnUnknownResetIsWaitedForTheLongestCooldown(): void
    {
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturn(new RankedAccounts([], [new LeftOutAccount(new Account(Provider::ClaudeCode, 'default'), LeftOutCause::AtWeeklyCeiling, null)]));

        self::assertSame(AccountCooldowns::LONGEST_SECONDS, $this->waitOf($this->logins(ranking: $ranking)));
    }

    public function testADumpShowsNoToken(): void
    {
        self::assertStringNotContainsString('PLANT', print_r($this->logins(), true));
        self::assertStringNotContainsString('PLANT', print_r($this->login(), true));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-25 10:00:00');
        $this->cooldowns = new AccountWindowsOnAClock($this->clock, ['claude_code' => ['default', 'team']]);
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
    }

    private function login(?AccountCooldowns $cooldowns = null): AccountLogin
    {
        return $this->logins($cooldowns)->claudeCode();
    }

    /**
     * @param array<string, string> $tokens
     */
    private function logins(?AccountCooldowns $cooldowns = null, array $tokens = self::TOKENS, ?AccountRanking $ranking = null): EnvironmentAccountLogins
    {
        $ranking ??= new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);

        return new EnvironmentAccountLogins($tokens, $cooldowns ?? $this->cooldowns, new NoPinnedProviderCooldowns(), $ranking, $this->clock);
    }

    private function waitOf(EnvironmentAccountLogins $logins): int
    {
        try {
            $logins->claudeCode();
        } catch (EveryAccountCoolingDown $out) {
            return $out->secondsUntilAnAccountIsFree;
        }

        self::fail('A login was given though no account can start.');
    }

    // Rejected inside record(), because only there does a rejection land after the decision's check and before the next one.
    private function loginsRejectedWhileThePickIsRecorded(int $secondsBefore): EnvironmentAccountLogins
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback(fn (): int => $this->isRejected ? 60 : $secondsBefore);
        $cooldowns->method('isRejected')->willReturnCallback(fn (): bool => $this->isRejected);
        $cooldowns->method('isEveryAccountRejected')->willReturnCallback(fn (): bool => $this->isRejected);

        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static fn (array $accounts): RankedAccounts => new RankedAccounts(array_values(array_filter($accounts, static fn (mixed $account): bool => $account instanceof Account)), []));
        $ranking->method('record')->willReturnCallback(function (): void {
            $this->isRejected = true;
        });

        return $this->logins($cooldowns, ranking: $ranking);
    }

    /**
     * @param array<string, int> $seconds
     */
    private function rankingThatCoolsDown(array $seconds): AccountRanking
    {
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnOnConsecutiveCalls(new RankedAccounts(array_map(static fn (string $name): Account => new Account(Provider::ClaudeCode, $name), array_keys(self::TOKENS)), []), new RankedAccounts([], []), new RankedAccounts([], []));
        $ranking->method('record')->willReturnCallback(function () use ($seconds): void {
            foreach ($seconds as $name => $wait) {
                $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, $name), $wait);
            }
        });

        return $ranking;
    }

    private function atItsWeeklyCeilingUntil(string $name, string $reset): void
    {
        $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::Weekly, new Usage(95.0, $this->clock->now()->modify($reset))));
    }

    private function atItsCeilingFor(string $name, int $hours): void
    {
        $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::FiveHour, new Usage(95.0, $this->clock->now()->modify('+'.$hours.' hours'))));
    }
}
