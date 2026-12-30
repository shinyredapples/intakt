<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\LoginPick;
use Intakt\Core\Ai\Infrastructure\LoginReading;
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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

#[CoversClass(EnvironmentAccountLogins::class)]
#[CoversClass(AccountLogin::class)]
#[CoversClass(LoginReading::class)]
#[CoversClass(LoginPick::class)]
#[UsesClass(Account::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(EveryKeyRejected::class)]
#[UsesClass(NoAccountEnabled::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(CoolingAccounts::class)]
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
    private HoldsInMemory $holds;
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

    public function testAnAccountACallMayNotUseIsPassedOver(): void
    {
        self::assertSame('claude_code.team', $this->logins()->claudeCode('claude_code.default')->account->key());
        self::assertSame('claude_code.default', $this->logins()->claudeCode('claude_code.team')->account->key());
    }

    public function testTheOnlyLoginACallMayNotUseIsAWaitAndNoMissingLogin(): void
    {
        $this->expectException(EveryAccountCoolingDown::class);

        $this->logins(tokens: ['default' => 'PLANT-first'])->claudeCode('claude_code.default');
    }

    public function testAnAccountACallMayNotUseIsRecordedAsLeftOutWhileItCoolsDown(): void
    {
        $this->coolDown(['default' => 60]);

        self::assertSame('claude_code.team', $this->logins()->claudeCode('claude_code.default')->account->key());
        self::assertSame('team', $this->picks->recorded[0]->picked?->name);
        self::assertEquals([$this->left('default', LeftOutCause::CoolingDown, '+60 seconds')], $this->picks->recorded[0]->leftOut);
    }

    public function testAnAccountACallMayNotUseIsNotRecordedAsLeftOutWhileNothingHoldsIt(): void
    {
        $this->logins()->claudeCode('claude_code.default');

        self::assertSame([], $this->picks->recorded[0]->leftOut);
    }

    public function testAnAccountACallMayNotUseIsRecordedWithItsCeilingWhenThatEndsAfterItsCooldown(): void
    {
        $this->coolDown(['default' => 60]);
        $this->atItsWeeklyCeilingUntil('default', '+2 days');

        $this->logins()->claudeCode('claude_code.default');

        self::assertEquals([$this->left('default', LeftOutCause::AtWeeklyCeiling, '+2 days')], $this->picks->recorded[0]->leftOut);
    }

    public function testAPickWithNoAccountNamesTheResetOfTheOneACallMayNotUseAndWaitsForTheOtherOnly(): void
    {
        $this->coolDown(['default' => 60]);
        $this->atItsWeeklyCeilingUntil('team', '+3 days');

        self::assertSame(259200, $this->waitOf($this->logins(), 'claude_code.default'));
        self::assertNull($this->picks->recorded[0]->picked);
        self::assertEquals([$this->left('team', LeftOutCause::AtWeeklyCeiling, '+3 days'), $this->left('default', LeftOutCause::CoolingDown, '+60 seconds')], $this->picks->recorded[0]->leftOut);
    }

    public function testTheOnlyLoginACallMayNotUseIsRecordedWithItsResetWhileItCoolsDown(): void
    {
        $this->coolDown(['default' => 60]);

        self::assertSame(AccountCooldowns::LONGEST_SECONDS, $this->waitOf($this->logins(tokens: ['default' => 'PLANT-first']), 'claude_code.default'));
        self::assertNull($this->picks->recorded[0]->picked);
        self::assertEquals([$this->left('default', LeftOutCause::CoolingDown, '+60 seconds')], $this->picks->recorded[0]->leftOut);
    }

    public function testTheOnlyLoginACallMayNotUseIsNoPickWhileNothingHoldsIt(): void
    {
        self::assertSame(AccountCooldowns::LONGEST_SECONDS, $this->waitOf($this->logins(tokens: ['default' => 'PLANT-first']), 'claude_code.default'));
        self::assertSame([], $this->picks->recorded);
    }

    public function testEveryKeyRejectedBesideAnAccountACallMayNotUseIsNothingToWaitFor(): void
    {
        $this->expectException(EveryKeyRejected::class);

        $this->logins($this->cooldownsBesideARejectedKey(60))->claudeCode('claude_code.team');
    }

    public function testTheRejectedKeyOfTheOnlyLoginACallMayNotUseIsAWait(): void
    {
        $logins = $this->logins($this->cooldownsBesideARejectedKey(60), ['default' => 'PLANT-first']);

        self::assertSame(AccountCooldowns::LONGEST_SECONDS, $this->waitOf($logins, 'claude_code.default'));
    }

    public function testNoLoginAtAllIsAWaitForACallThatMayNotUseAnAccount(): void
    {
        self::assertSame(AccountCooldowns::LONGEST_SECONDS, $this->waitOf($this->logins(tokens: []), 'claude_code.default'));
        self::assertSame([], $this->picks->recorded);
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

    /**
     * @param list<string> $pickAndLogin
     */
    #[TestWith([1, true, ['default', 'default']], 'it ends during the decision that is recorded')]
    #[TestWith([2, true, ['team', 'default']], 'it ends during the decision after the write')]
    #[TestWith([1, false, ['team', 'team']], 'it starts during the decision that is recorded')]
    public function testACooldownThatChangesInsideADecisionCountsAsTheOneReadSeesIt(int $read, bool $isCooling, array $pickAndLogin): void
    {
        self::assertSame($pickAndLogin, $this->pickAndLoginOf($this->cooldownsThatChangeInside($read, $isCooling)));
    }

    /**
     * @param list<string> $pickAndLogin
     */
    #[TestWith([60, null, ['default', 'default']], 'free')]
    #[TestWith([1, '-200 milliseconds', ['default', 'default']], 'a stored reset that has passed')]
    #[TestWith([0, '+60 seconds', ['team', 'team']], 'cooling')]
    public function testTheInstantAnAccountIsFreeDecidesAndNotItsSeconds(int $seconds, ?string $freeAt, array $pickAndLogin): void
    {
        $end = null === $freeAt ? null : $this->clock->now()->modify($freeAt);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback(static fn (Account $account): int => 'default' === $account->name ? $seconds : 0);
        $cooldowns->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => 'default' === $account->name ? $end : null);

        self::assertSame($pickAndLogin, $this->pickAndLoginOf($cooldowns));
    }

    public function testEveryRejectedKeyIsNothingToWaitFor(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(fn (): ?DateTimeImmutable => $this->inSeconds(60));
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
        $cooldowns->method('freeAt')->willReturnCallback(fn (Account $account): ?DateTimeImmutable => $this->inSeconds('team' === $account->name ? 60 : 0));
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
        $cooldowns->method('freeAt')->willReturnCallback(fn (): ?DateTimeImmutable => $this->inSeconds(60));
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        self::assertSame(60, $this->waitOf($this->logins($cooldowns)));
    }

    public function testAKeyRejectedAfterItsCooldownReadIsNotTheRecordedPick(): void
    {
        $until = null;
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(static function (Account $account) use (&$until): ?DateTimeImmutable {
            return 'default' === $account->name ? $until : null;
        });
        $cooldowns->method('isRejected')->willReturnCallback(function (Account $account) use (&$until): bool {
            if ('default' !== $account->name) {
                return false;
            }

            $until = $this->clock->now()->modify('+60 seconds');

            return true;
        });

        self::assertSame(['team', 'team'], $this->pickAndLoginOf($cooldowns));
        self::assertEquals([new LeftOutAccount(new Account(Provider::ClaudeCode, 'default'), LeftOutCause::CoolingDown, $until)], $this->picks->recorded[0]->leftOut);
    }

    public function testAKeyThatStaysRejectedWithoutACooldownIsNeverTheRecordedPick(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturn(null);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        self::assertSame(['team', 'team'], $this->pickAndLoginOf($cooldowns));
        self::assertSame(['default'], array_map(static fn (LeftOutAccount $left): string => $left->account->name, $this->picks->recorded[0]->leftOut));
    }

    public function testARejectedKeyWithoutACooldownIsNoWait(): void
    {
        self::assertSame(300, $this->waitOf($this->logins($this->cooldownsBesideARejectedKey(0))));
    }

    public function testARejectedKeyWhoseCooldownRunsIsTheShorterWait(): void
    {
        self::assertSame(60, $this->waitOf($this->logins($this->cooldownsBesideARejectedKey(60))));
    }

    #[TestWith([LeftOutCause::CoolingDown], 'a hold')]
    #[TestWith([LeftOutCause::AtWeeklyCeiling], 'a ceiling')]
    public function testARejectedKeyWhoseRecordedEndHasPassedIsNoWait(LeftOutCause $cause): void
    {
        $left = new LeftOutAccount(new Account(Provider::ClaudeCode, 'default'), $cause, $this->clock->now());
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturn(new RankedAccounts([new Account(Provider::ClaudeCode, 'team')], [$left]));

        self::assertSame(300, $this->waitOf($this->logins($this->cooldownsBesideARejectedKey(0), ranking: $ranking)));
    }

    #[TestWith([0, 172800], 'no cooldown')]
    #[TestWith([60, 60], 'a running cooldown')]
    public function testARejectedKeyAtACeilingWithoutAResetIsOnlyTheWaitOfItsCooldown(int $cooldown, int $wait): void
    {
        $ceiling = fn (string $name, ?DateTimeImmutable $reset): LeftOutAccount => new LeftOutAccount(new Account(Provider::ClaudeCode, $name), LeftOutCause::AtWeeklyCeiling, $reset);
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturn(new RankedAccounts([], [$ceiling('default', null), $ceiling('team', $this->inSeconds(172800))]));
        $ends = ['default' => $this->inSeconds($cooldown), 'team' => null];
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => $ends[$account->name]);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        self::assertSame($wait, $this->waitOf($this->logins($cooldowns, ranking: $ranking)));
    }

    #[TestWith([false], 'no cooldown')]
    #[TestWith([true], 'an expired cooldown')]
    public function testARejectedKeyThatNothingHoldsIsRecordedWithoutAReset(bool $hasExpired): void
    {
        $ends = ['default' => $hasExpired ? $this->clock->now()->modify('-1 second') : null, 'team' => $this->inSeconds(300)];
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => $ends[$account->name]);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        self::assertSame(300, $this->waitOf($this->logins($cooldowns)));
        $resets = array_column(array_map(static fn (LeftOutAccount $left): array => [$left->account->name, $left->resetsAt], $this->picks->recorded[0]->leftOut), 1, 0);
        ksort($resets);
        self::assertEquals(['default' => null, 'team' => $ends['team']], $resets);
    }

    // The hold ends inside the cooldown read of the decision that is recorded, because only there has the ranking left the account out of a pick that its login then differs from.
    /**
     * @param list<string> $tokens
     * @param list<string> $pickAndLogin
     */
    #[TestWith([['default'], ['default', 'default']], 'the only account')]
    #[TestWith([['default', 'team'], ['team', 'default']], 'after the order of the ranking, beside a free account')]
    public function testAHoldThatEndsDuringTheCooldownReadIsNotLeftOutOfTheRecordedPick(array $tokens, array $pickAndLogin): void
    {
        $this->holds->coolDown(new Account(Provider::ClaudeCode, 'default'), $this->clock->now()->modify('+1 second'));
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(function (): ?DateTimeImmutable {
            $this->clock->sleep(1);

            return null;
        });

        $login = $this->logins($cooldowns, array_intersect_key(self::TOKENS, array_flip($tokens)))->claudeCode();

        self::assertSame([$pickAndLogin, []], [[$this->picks->recorded[0]->picked?->name, $login->account->name], $this->picks->recorded[0]->leftOut]);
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

    public function testATokenIsGivenWithoutTheWhitespaceAroundIt(): void
    {
        self::assertTrue('PLANT-first' === $this->logins(tokens: ['default' => " PLANT-first\n"])->claudeCode()->token());
    }

    // Cooled while the pick is recorded, because another worker's limit can land between the decision and the login.
    public function testAnAccountThatCoolsDownAfterTheDecisionIsPassedOver(): void
    {
        $ranking = $this->rankingThat(record: fn () => $this->coolDown(['default' => 60]));

        self::assertSame('claude_code.team', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testEveryAccountThatCoolsDownAfterTheDecisionGivesNoLoginUntilTheFirstIsFree(): void
    {
        $ranking = $this->rankingThat(record: fn () => $this->coolDown(['default' => 90, 'team' => 60]));

        self::assertSame(60, $this->waitOf($this->logins(ranking: $ranking)));
    }

    public function testAnAccountThatReachesItsCeilingWhileThePickIsRecordedIsPassedOver(): void
    {
        $ranking = $this->rankingThat(record: fn () => $this->atItsCeilingFor('default', 5));

        self::assertSame('claude_code.team', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testTheAccountThatRanksFirstOnceThePickIsRecordedIsTaken(): void
    {
        $ranking = $this->rankingThat(record: fn () => $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'team'), UsageWindow::FiveHour, new Usage(10.0, $this->clock->now()->modify('+1 hour')))));

        self::assertSame('claude_code.team', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testAnAccountThatIsFreeAgainOnceThePickIsRecordedIsTaken(): void
    {
        $this->coolDown(['default' => 30, 'team' => 60]);
        $ranking = $this->rankingThat(record: fn () => $this->clock->sleep(30));

        self::assertSame('claude_code.default', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testACooldownThatStartsWhileAPickOfAccountsAtTheirCeilingIsRecordedIsTheWait(): void
    {
        $this->atItsWeeklyCeilingUntil('default', '+5 seconds');
        $ranking = $this->rankingThat(record: fn () => $this->coolDown(['default' => 60]));

        self::assertSame(60, $this->waitOf($this->logins(null, ['default' => 'PLANT-first'], $ranking)));
    }

    public function testAResetThatMovesWhileThePickIsRecordedIsTheWait(): void
    {
        $this->atItsWeeklyCeilingUntil('default', '+5 seconds');
        $ranking = $this->rankingThat(record: fn () => $this->atItsWeeklyCeilingUntil('default', '+2 days'));

        self::assertSame(172800, $this->waitOf($this->logins(null, ['default' => 'PLANT-first'], $ranking)));
    }

    // Cooled inside the ranking, because it reads the store after the cooldowns and a limit can land between the two reads.
    public function testAnAccountThatCoolsDownWhileItIsRankedAgainIsPassedOver(): void
    {
        $ranking = $this->rankingThat(rankAgain: fn () => $this->coolDown(['default' => 60]));

        self::assertSame('claude_code.team', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testEveryAccountThatCoolsDownWhileItIsRankedAgainIsTheWaitUntilTheFirstIsFree(): void
    {
        $this->atItsWeeklyCeilingUntil('team', '+5 seconds');
        $ranking = $this->rankingThat(rankAgain: fn () => $this->coolDown(['default' => 90, 'team' => 60]));

        self::assertSame(60, $this->waitOf($this->logins(ranking: $ranking)));
    }

    public function testACooldownThatEndsWhileItIsRankedAgainGivesTheLogin(): void
    {
        $this->coolDown(['default' => 5, 'team' => 60]);
        $ranking = $this->rankingThat(rankAgain: fn () => $this->clock->sleep(5));

        self::assertSame('claude_code.default', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testAPreferredAccountWhoseCooldownEndsWhileItIsRankedAgainIsTakenBeforeAFreeOne(): void
    {
        $this->coolDown(['default' => 5]);
        $ranking = $this->rankingThat(rankAgain: fn () => $this->clock->sleep(5));

        self::assertSame('claude_code.default', $this->logins(ranking: $ranking)->claudeCode()->account->key());
    }

    public function testACeilingThatEndsWhileItIsRankedAgainIsASecondsWait(): void
    {
        $this->atItsWeeklyCeilingUntil('default', '+5 seconds');
        $this->atItsWeeklyCeilingUntil('team', '+2 days');
        $ranking = $this->rankingThat(rankAgain: fn () => $this->clock->sleep(5));

        self::assertSame(1, $this->waitOf($this->logins(ranking: $ranking)));
    }

    public function testAnAccountABudgetHoldLeavesOutIsWaitedForThoughNoCooldownRuns(): void
    {
        $this->holds->coolDown(new Account(Provider::ClaudeCode, 'default'), $this->clock->now()->modify('+300 seconds'));

        self::assertSame(300, $this->waitOf($this->logins(tokens: ['default' => 'PLANT-first'])));
    }

    public function testAKeyRejectedBetweenItsLastTwoReadsIsPassedOver(): void
    {
        $cooldowns = $this->cooldownsRejectedAtTheLastRead(['default']);

        self::assertSame('claude_code.team', $this->login($cooldowns)->account->key());
    }

    public function testEveryKeyRejectedBetweenItsLastTwoReadsIsNothingToWaitFor(): void
    {
        $cooldowns = $this->cooldownsRejectedAtTheLastRead(['default', 'team']);

        $this->expectException(EveryKeyRejected::class);

        $this->login($cooldowns);
    }

    public function testAKeyRejectedBetweenItsLastTwoReadsBesideALongerLimitIsTheWait(): void
    {
        $cooldowns = $this->cooldownsRejectedAtTheLastRead(['default'], teamSeconds: 300);

        self::assertSame(60, $this->waitOf($this->logins($cooldowns)));
    }

    /**
     * @param 'isRejected'|'freeAt' $slowRead
     */
    #[TestWith(['isRejected', true], 'the check of a rejected key')]
    #[TestWith(['isRejected', false], 'the check of a key that is not rejected')]
    #[TestWith(['freeAt', false], 'the read of the other account')]
    public function testTheWaitIsWhatIsLeftAfterTheLastRead(string $slowRead, bool $isRejected): void
    {
        self::assertSame(10, $this->waitOf($this->logins($this->cooldownsReadSlowly($slowRead, 50, $isRejected))));
    }

    public function testAWaitIsCountedToTheStoredResetOfAFractionalClock(): void
    {
        self::assertSame(10, $this->waitOf($this->logins($this->cooldownsThatEndAt('10:01:00', during: '10:00:50.1'), ['default' => 'PLANT-first'])));
    }

    public function testACooldownWhoseStoredResetHasPassedByAFractionGivesTheLogin(): void
    {
        self::assertSame('claude_code.default', $this->logins($this->cooldownsThatEndAt('10:01:00', during: '10:01:00.2'), ['default' => 'PLANT-first'])->claudeCode()->account->key());
    }

    public function testARejectedKeyLeftOutAtItsCeilingIsWaitedForUntilTheRecordedReset(): void
    {
        $this->atItsCeilingFor('default', 2);
        $cooldowns = $this->cooldownsRejectedAtTheLastRead(['default'], teamSeconds: 90000);

        self::assertSame(7200, $this->waitOf($this->logins($cooldowns)));
    }

    public function testACooldownThatEndsDuringALaterReadGivesTheLogin(): void
    {
        self::assertSame('claude_code.default', $this->login($this->cooldownsReadSlowly('freeAt', 60))->account->key());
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
        $this->holds = new HoldsInMemory($this->clock);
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
        return new EnvironmentAccountLogins($tokens, $cooldowns ?? $this->cooldowns, $ranking ?? $this->measuredRanking(), $this->clock, self::createStub(EnabledAccounts::class), EnvironmentAccountLoginsOfCodexTest::withoutCodexLogins($this->clock), new NullLogger());
    }

    private function inSeconds(int $seconds): ?DateTimeImmutable
    {
        return 0 < $seconds ? $this->clock->now()->modify(sprintf('+%d seconds', $seconds)) : null;
    }

    private function waitOf(EnvironmentAccountLogins $logins, ?string $except = null): int
    {
        try {
            $logins->claudeCode($except);
        } catch (EveryAccountCoolingDown $out) {
            return $out->secondsUntilAnAccountIsFree;
        }

        self::fail('A login was given though no account can start.');
    }

    // The first account's cooldown ends or starts inside the given read of it, and both questions answer from that state, because a decision that asks twice would see it before and after.
    private function cooldownsThatChangeInside(int $read, bool $isCooling): AccountCooldowns
    {
        $reads = 0;
        $seconds = static function (Account $account) use (&$reads, $read, $isCooling): int {
            return 'default' === $account->name ? 60 * (int) ($isCooling !== $reads >= $read) : 0;
        };
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback($seconds);
        $cooldowns->method('freeAt')->willReturnCallback(function (Account $account) use ($seconds, &$reads): ?DateTimeImmutable {
            $reads += (int) ('default' === $account->name);

            return $this->inSeconds($seconds($account));
        });

        return $cooldowns;
    }

    /**
     * @return list<string|null>
     */
    private function pickAndLoginOf(AccountCooldowns $cooldowns): array
    {
        $login = $this->login($cooldowns);

        return [$this->picks->recorded[0]->picked?->name, $login->account->name];
    }

    private function cooldownsBesideARejectedKey(int $seconds): AccountCooldowns
    {
        $windows = ['default' => $seconds, 'team' => 300];
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(fn (Account $account): ?DateTimeImmutable => $this->inSeconds($windows[$account->name]));
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => 'default' === $account->name);

        return $cooldowns;
    }

    // Rejected by the question itself once a pick is recorded, because only there does a rejection land after the cooldown was read as 0.
    /**
     * @param list<string> $rejected
     */
    private function cooldownsRejectedAtTheLastRead(array $rejected, int $teamSeconds = 0): AccountCooldowns
    {
        /** @var array<string, int> $windows */
        $windows = [];
        $cooldowns = self::createStub(AccountCooldowns::class);
        $seconds = static function (Account $account) use (&$windows, $teamSeconds): int {
            return $windows[$account->name] ?? ('team' === $account->name ? $teamSeconds : 0);
        };
        $cooldowns->method('freeAt')->willReturnCallback(fn (Account $account): ?DateTimeImmutable => $this->inSeconds($seconds($account)));
        $cooldowns->method('isRejected')->willReturnCallback(function (Account $account) use (&$windows, $rejected): bool {
            if ([] === $this->picks->recorded || !in_array($account->name, $rejected, true)) {
                return false;
            }

            $windows[$account->name] = 60;

            return true;
        });

        return $cooldowns;
    }

    // Slow once the pick is recorded and after the first account's last cooldown read, because only a read behind it can make that one old.
    /**
     * @param 'isRejected'|'freeAt' $slowRead
     */
    private function cooldownsReadSlowly(string $slowRead, int $seconds, bool $isRejected = false): AccountCooldowns
    {
        $ends = ['default' => $this->clock->now()->modify('+60 seconds'), 'team' => $this->clock->now()->modify('+300 seconds')];
        $reads = 0;
        $inCheck = 'isRejected' === $slowRead ? $seconds : 0;
        $left = fn (Account $account): int => max(0, $ends[$account->name]->getTimestamp() - $this->clock->now()->getTimestamp());
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(function (Account $account) use ($left, &$reads, $slowRead, $seconds): ?DateTimeImmutable {
            if ('freeAt' === $slowRead && 'team' === $account->name && [] !== $this->picks->recorded && 1 === ++$reads) {
                $this->clock->sleep($seconds);
            }

            return $this->inSeconds($left($account));
        });
        $cooldowns->method('isRejected')->willReturnCallback(function (Account $account) use ($inCheck, $isRejected): bool {
            if ([] === $this->picks->recorded || 'default' !== $account->name) {
                return false;
            }

            $this->clock->sleep($inCheck);

            return $isRejected;
        });

        return $cooldowns;
    }

    // Read at a fraction of a second and moved on inside the last check, because only then do whole seconds added to the clock differ from the stored reset.
    private function cooldownsThatEndAt(string $reset, string $during): AccountCooldowns
    {
        $this->clock->modify('10:00:00.8');
        $end = $this->clock->now()->modify($reset);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturn($end);
        $cooldowns->method('isRejected')->willReturnCallback(function () use ($during): bool {
            if ([] !== $this->picks->recorded) {
                $this->clock->modify($during);
            }

            return false;
        });

        return $cooldowns;
    }

    // Rejected inside record(), because only there does a rejection land after the decision's check and before the next one.
    private function loginsRejectedWhileThePickIsRecorded(int $secondsBefore): EnvironmentAccountLogins
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(fn (): ?DateTimeImmutable => $this->inSeconds($this->isRejected ? 60 : $secondsBefore));
        $cooldowns->method('isRejected')->willReturnCallback(fn (): bool => $this->isRejected);
        $cooldowns->method('isEveryAccountRejected')->willReturnCallback(fn (): bool => $this->isRejected);

        $ranking = $this->rankingThat(record: fn (): bool => $this->isRejected = true);

        return $this->logins($cooldowns, ranking: $ranking);
    }

    /**
     * @param array<string, int> $seconds
     */
    private function coolDown(array $seconds): void
    {
        foreach ($seconds as $name => $wait) {
            $this->cooldowns->coolDown(new Account(Provider::ClaudeCode, $name), $wait);
        }
    }

    // The real ranking with the change inside it, because a race is proved by one forced order.
    private function rankingThat(?Closure $record = null, ?Closure $rankAgain = null): AccountRanking
    {
        return new RankingWithAChangeInside($this->measuredRanking(), $record, $rankAgain);
    }

    private function measuredRanking(): AccountRanking
    {
        return new MeasuredRoomRanking($this->holds, new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);
    }

    private function atItsWeeklyCeilingUntil(string $name, string $reset): void
    {
        $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::Weekly, new Usage(95.0, $this->clock->now()->modify($reset))));
    }

    private function atItsCeilingFor(string $name, int $hours): void
    {
        $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::FiveHour, new Usage(95.0, $this->clock->now()->modify('+'.$hours.' hours'))));
    }

    private function left(string $name, LeftOutCause $cause, string $until): LeftOutAccount
    {
        return new LeftOutAccount(new Account(Provider::ClaudeCode, $name), $cause, $this->clock->now()->modify($until));
    }
}
