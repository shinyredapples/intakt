<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Build\Contract\AutomatedBuilds;
use Intakt\Core\Build\UseCase\BuildTask\BuildLogin;
use Intakt\Core\Build\UseCase\BuildTask\NextBuildAccount;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(NextBuildAccount::class)]
#[UsesClass(BuildLogin::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
final class NextBuildAccountTest extends TestCase
{
    private PicksInMemory $picks;

    private MockClock $clock;

    public function testTheNextPickedAccountIsTakenAndTheHandOffRecorded(): void
    {
        $next = $this->accounts($this->loginsGiving('team'))->after($this->login('default'));

        self::assertSame('PLANT-team', $next?->token());
        $handOff = $this->picks->handOffs[0];
        self::assertSame(['claude_code.default', HandOffCause::Limit, 'claude_code.team'], [$handOff->left->key(), $handOff->cause, $handOff->took->key()]);
        self::assertEquals($this->clock->now(), $handOff->at);
    }

    public function testTheLimitedAccountPickedAgainIsNoHandOff(): void
    {
        self::assertNull($this->accounts($this->loginsGiving('default'))->after($this->login('default')));
        self::assertSame([], $this->picks->handOffs);
    }

    public function testNoFreeAccountIsNoHandOff(): void
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willThrowException(new EveryAccountCoolingDown(Provider::ClaudeCode, 60));

        self::assertNull($this->accounts($logins)->after($this->login('default')));
        self::assertSame([], $this->picks->handOffs);
    }

    #[TestWith(['+1 second', 1], 'a second ahead')]
    #[TestWith(['+0 seconds', null], 'just passed')]
    #[TestWith([null, null], 'none named')]
    public function testTheLimitedAccountCoolsDownUntilItsResetOrAsLongAsItsPlanSays(?string $reset, ?int $seconds): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(null === $seconds ? self::never() : self::once())->method('coolDownLimited')->with($this->login('default')->account, $seconds);
        $cooldowns->expects(null === $seconds ? self::once() : self::never())->method('coolDownUntilPlanResets')->with($this->login('default')->account);
        $limit = new AccountLimit(null === $reset ? null : $this->clock->now()->modify($reset), '');

        $this->accounts($this->loginsGiving('team'), $cooldowns)->coolDown(new BuildJobOutcome(
            BuildVerdict::Built,
            login: $this->login('default'),
            limit: $limit,
        ));
    }

    public function testAnAccountThatWasNotLimitedDoesNotCoolDown(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method(self::anything());

        $this->accounts($this->loginsGiving('team'), $cooldowns)->coolDown(new BuildJobOutcome(BuildVerdict::Built, login: $this->login('default')));
    }

    protected function setUp(): void
    {
        $this->picks = new PicksInMemory();
        $this->clock = new MockClock('2026-12-26 10:00:00 UTC');
    }

    private function loginsGiving(string $name): AccountLogins
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn($this->login($name));

        return $logins;
    }

    private function accounts(AccountLogins $logins, ?AccountCooldowns $cooldowns = null): NextBuildAccount
    {
        return new NextBuildAccount(new BuildLogin($logins, AutomatedBuilds::WithADummyLogin), $cooldowns ?? self::createStub(AccountCooldowns::class), $this->picks, $this->clock);
    }

    private function login(string $name): AccountLogin
    {
        return new AccountLogin(new Account(Provider::ClaudeCode, $name), 'PLANT-'.$name);
    }
}
