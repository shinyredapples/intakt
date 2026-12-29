<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// The whole table of states of one usable login at one moment, because each review round found a state the single tests did not name. The account beside it ends last, so its end is the wait when the first has none.
#[CoversClass(LoginReading::class)]
#[CoversClass(EnvironmentAccountLogins::class)]
#[CoversClass(LoginPick::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(RankedAccounts::class)]
final class LoginStatesTest extends TestCase
{
    private const int THE_OTHERS_END = 172800;

    private MockClock $clock;
    private ?RankedAccounts $recorded = null;

    /**
     * @param array{bool, array{LeftOutCause, int|null}|null, int|null} $state
     * @param array{array{LeftOutCause, int|null}|null, int|null}       $expected
     */
    #[DataProvider('states')]
    public function testTheStateOfAnAccountDecidesItsPickItsLoginItsRecordedResetAndItsWait(array $state, array $expected): void
    {
        [$isRejected, $rankedOut, $cooldown] = $state;
        [$recorded, $wait] = $expected;

        $logins = new EnvironmentAccountLogins(['default' => 'PLANT-first', 'team' => 'PLANT-second'], $this->cooldowns($isRejected, $cooldown), $this->ranking($rankedOut), $this->clock, self::createStub(EnabledAccounts::class), EnvironmentAccountLoginsOfCodexTest::withoutCodexLogins($this->clock), new NullLogger());
        $outcome = $this->outcomeOf($logins);

        self::assertSame($wait ?? 'default', $outcome);
        self::assertEquals([] === $this->leftOut($recorded) ? [$this->account('default')] : [], $this->recorded?->inOrder);
        self::assertEquals([...$this->leftOut($recorded), new LeftOutAccount($this->account('team'), LeftOutCause::CoolingDown, $this->instant(self::THE_OTHERS_END))], $this->recordedByName());
    }

    /**
     * @return iterable<string, array{array{bool, array{LeftOutCause, int|null}|null, int|null}, array{array{LeftOutCause, int|null}|null, int|null}}>
     */
    public static function states(): iterable
    {
        $hold = LeftOutCause::CoolingDown;
        $ceiling = LeftOutCause::AtWeeklyCeiling;

        yield 'free' => [[false, null, null], [null, null]];
        yield 'free, its cooldown over' => [[false, null, -1], [null, null]];
        yield 'cooling' => [[false, null, 60], [[$hold, 60], 60]];
        yield 'held' => [[false, [$hold, 300], null], [[$hold, 300], 300]];
        yield 'held, its cooldown over' => [[false, [$hold, 300], -1], [[$hold, 300], 300]];
        yield 'held past its cooldown' => [[false, [$hold, 300], 60], [[$hold, 300], 300]];
        yield 'cooling past its hold' => [[false, [$hold, 60], 300], [[$hold, 300], 300]];
        yield 'its hold over' => [[false, [$hold, -1], null], [null, null]];
        yield 'its hold and its cooldown over' => [[false, [$hold, -1], -1], [null, null]];
        yield 'cooling, its hold over' => [[false, [$hold, -1], 60], [[$hold, 60], 60]];
        yield 'held with no end named' => [[false, [$hold, null], null], [[$hold, null], 86400]];
        yield 'cooling, held with no end named' => [[false, [$hold, null], 60], [[$hold, null], 86400]];
        yield 'at a ceiling' => [[false, [$ceiling, 300], null], [[$ceiling, 300], 300]];
        yield 'at a ceiling, its cooldown over' => [[false, [$ceiling, 300], -1], [[$ceiling, 300], 300]];
        yield 'at a ceiling past its cooldown' => [[false, [$ceiling, 300], 60], [[$ceiling, 300], 300]];
        yield 'cooling past its ceiling' => [[false, [$ceiling, 60], 300], [[$hold, 300], 300]];
        yield 'its ceiling over' => [[false, [$ceiling, -1], null], [[$ceiling, -1], 1]];
        yield 'cooling, its ceiling over' => [[false, [$ceiling, -1], 60], [[$hold, 60], 60]];
        yield 'at a ceiling with no reset named' => [[false, [$ceiling, null], null], [[$ceiling, null], 86400]];
        yield 'at a ceiling with no reset named, its cooldown over' => [[false, [$ceiling, null], -1], [[$ceiling, null], 86400]];
        yield 'cooling, at a ceiling with no reset named' => [[false, [$ceiling, null], 60], [[$ceiling, null], 86400]];
        yield 'rejected' => [[true, null, null], [[$hold, null], 172800]];
        yield 'rejected, its cooldown over' => [[true, null, -1], [[$hold, null], 172800]];
        yield 'rejected, cooling' => [[true, null, 60], [[$hold, 60], 60]];
        yield 'rejected, held' => [[true, [$hold, 300], null], [[$hold, 300], 300]];
        yield 'rejected, held past its cooldown' => [[true, [$hold, 300], 60], [[$hold, 300], 300]];
        yield 'rejected, cooling past its hold' => [[true, [$hold, 60], 300], [[$hold, 300], 300]];
        yield 'rejected, its hold over' => [[true, [$hold, -1], null], [[$hold, null], 172800]];
        yield 'rejected, its hold and its cooldown over' => [[true, [$hold, -1], -1], [[$hold, null], 172800]];
        yield 'rejected, cooling, its hold over' => [[true, [$hold, -1], 60], [[$hold, 60], 60]];
        yield 'rejected, held with no end named' => [[true, [$hold, null], null], [[$hold, null], 172800]];
        yield 'rejected, cooling, held with no end named' => [[true, [$hold, null], 60], [[$hold, 60], 60]];
        yield 'rejected, at a ceiling' => [[true, [$ceiling, 300], null], [[$ceiling, 300], 300]];
        yield 'rejected, at a ceiling past its cooldown' => [[true, [$ceiling, 300], 60], [[$ceiling, 300], 300]];
        yield 'rejected, cooling past its ceiling' => [[true, [$ceiling, 60], 300], [[$hold, 300], 300]];
        yield 'rejected, its ceiling over' => [[true, [$ceiling, -1], null], [[$ceiling, null], 172800]];
        yield 'rejected, its ceiling and its cooldown over' => [[true, [$ceiling, -1], -1], [[$ceiling, null], 172800]];
        yield 'rejected, cooling, its ceiling over' => [[true, [$ceiling, -1], 60], [[$hold, 60], 60]];
        yield 'rejected, at a ceiling with no reset named' => [[true, [$ceiling, null], null], [[$ceiling, null], 172800]];
        yield 'rejected, at a ceiling with no reset named, its cooldown over' => [[true, [$ceiling, null], -1], [[$ceiling, null], 172800]];
        yield 'rejected, cooling, at a ceiling with no reset named' => [[true, [$ceiling, null], 60], [[$hold, 60], 60]];
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-25 10:00:00');
    }

    private function cooldowns(bool $isRejected, ?int $cooldown): AccountCooldowns
    {
        $ends = ['default' => $this->instant($cooldown), 'team' => $this->instant(self::THE_OTHERS_END)];
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('freeAt')->willReturnCallback(static fn (Account $account): ?DateTimeImmutable => $ends[$account->name]);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => $isRejected && 'default' === $account->name);

        return $cooldowns;
    }

    /**
     * @param array{LeftOutCause, int|null}|null $rankedOut
     */
    private function ranking(?array $rankedOut): AccountRanking
    {
        $leftOut = $this->leftOut($rankedOut);
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturn(new RankedAccounts([] === $leftOut ? [$this->account('default'), $this->account('team')] : [$this->account('team')], $leftOut));
        $ranking->method('record')->willReturnCallback(function (RankedAccounts $pick): void {
            $this->recorded = $pick;
        });

        return $ranking;
    }

    private function outcomeOf(EnvironmentAccountLogins $logins): int|string
    {
        try {
            return $logins->claudeCode()->account->name;
        } catch (EveryAccountCoolingDown $out) {
            return $out->secondsUntilAnAccountIsFree;
        }
    }

    /**
     * @param array{LeftOutCause, int|null}|null $entry
     *
     * @return list<LeftOutAccount>
     */
    private function leftOut(?array $entry): array
    {
        return null === $entry ? [] : [new LeftOutAccount($this->account('default'), $entry[0], $this->instant($entry[1]))];
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function instant(?int $seconds): ?DateTimeImmutable
    {
        return null === $seconds ? null : $this->clock->now()->modify(sprintf('%+d seconds', $seconds));
    }

    // By name, because an account that cools down is listed after the ones the ranking left out.
    /**
     * @return list<LeftOutAccount>
     */
    private function recordedByName(): array
    {
        $leftOut = $this->recorded->leftOut ?? [];
        usort($leftOut, static fn (LeftOutAccount $one, LeftOutAccount $other): int => $one->account->name <=> $other->account->name);

        return $leftOut;
    }
}
