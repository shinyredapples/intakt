<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\LeftOutAccount;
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
        $cooldowns->method('isEveryAccountRejected')->willReturn(true);

        $this->expectException(EveryKeyRejected::class);

        $this->login($cooldowns);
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

    private function logins(?AccountCooldowns $cooldowns = null): EnvironmentAccountLogins
    {
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);

        return new EnvironmentAccountLogins(self::TOKENS, $cooldowns ?? $this->cooldowns, new NoPinnedProviderCooldowns(), $ranking, $this->clock);
    }

    private function atItsCeilingFor(string $name, int $hours): void
    {
        $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::FiveHour, new Usage(95.0, $this->clock->now()->modify('+'.$hours.' hours'))));
    }
}
