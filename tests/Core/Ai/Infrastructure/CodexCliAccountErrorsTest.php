<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\CodexAccountFailure;
use Intakt\Core\Ai\Infrastructure\CodexCliAccountErrors;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CodexCliAccountErrors::class)]
#[UsesClass(CodexAccountFailure::class)]
#[UsesClass(Account::class)]
#[UsesClass(CodexTokenRefresh::class)]
final class CodexCliAccountErrorsTest extends TestCase
{
    private const string USAGE_LIMIT = 'You\'ve hit your usage limit. Upgrade to Pro or try again in 3 days.';

    private const string LOST_LOGIN = 'Your access token could not be refreshed because your refresh token was already used.';

    private const string MODEL_NOT_IN_PLAN = 'To use Codex with your ChatGPT plan, upgrade to Plus.';

    public function testASpentPlanWaitsForThePlansResetAndHandsOnTheMessageThatMayNameIt(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::once())->method('coolDownUntilPlanResets')->with($this->codex(), self::USAGE_LIMIT, $this->jobStart());
        $cooldowns->expects(self::never())->method('coolDownRejected');
        $cooldowns->method('isCoolingDown')->willReturn(true);

        self::assertInstanceOf(RateLimitExceededException::class, new CodexCliAccountErrors($cooldowns, new NullLogger())->coolDownAfter($this->codex(), self::USAGE_LIMIT, $this->jobStart()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejections(): iterable
    {
        yield 'a lost login' => [self::LOST_LOGIN];
        yield 'a model outside the plan' => [self::MODEL_NOT_IN_PLAN];
    }

    #[DataProvider('rejections')]
    public function testARejectionTakesTheOnlyAccountOutAndLeavesNothingToWaitFor(string $error): void
    {
        $cooldowns = $this->windows('team');

        $rejected = new CodexCliAccountErrors($cooldowns, new NullLogger())->coolDownAfter($this->codex(), $error, $this->jobStart());

        self::assertInstanceOf(EveryKeyRejected::class, $rejected);
        self::assertTrue($cooldowns->isRejected($this->codex()));
    }

    // Not every account is out, because the reviewer can start again on the free one, as in the app's own process.
    public function testARejectionBesideAFreeAccountNamesTheRejectedAccountOnly(): void
    {
        self::assertInstanceOf(KeyRejected::class, new CodexCliAccountErrors($this->windows('team', 'spare'), new NullLogger())->coolDownAfter($this->codex(), self::LOST_LOGIN, $this->jobStart()));
    }

    public function testARejectionBesideALimitedAccountWaitsForThatAccount(): void
    {
        $cooldowns = $this->windows('team', 'spare');
        $cooldowns->coolDownLimited(new Account(Provider::Codex, 'spare'), 30);

        $waits = new CodexCliAccountErrors($cooldowns, new NullLogger())->coolDownAfter($this->codex(), self::LOST_LOGIN, $this->jobStart());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $waits);
        self::assertSame(30, $waits->secondsUntilAnAccountIsFree);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accountErrors(): iterable
    {
        yield 'a spent plan' => [self::USAGE_LIMIT];
        yield from self::rejections();
    }

    // Null, because the reviewer would start again at once on the account no store holds back.
    #[DataProvider('accountErrors')]
    public function testAnAccountErrorWhoseCooldownWasNotStoredIsNotNamed(string $error): void
    {
        self::assertNull(new CodexCliAccountErrors(new NoCooldowns(), new NullLogger())->coolDownAfter($this->codex(), $error, $this->jobStart()));
    }

    public function testAnAccountTakenOutBesideAFreeOneIsNamedAsRejected(): void
    {
        $cooldowns = $this->windows('team', 'spare');
        $cooldowns->coolDownRejected($this->codex());

        self::assertInstanceOf(KeyRejected::class, new CodexCliAccountErrors($cooldowns, new NullLogger())->rejectionOfTakenOut($this->codex()));
    }

    public function testAnAccountWhoseTakingOutWasNotStoredIsNotNamed(): void
    {
        self::assertNull(new CodexCliAccountErrors(new NoCooldowns(), new NullLogger())->rejectionOfTakenOut($this->codex()));
    }

    public function testAnErrorThatIsNoAccountErrorLeavesTheAccountAsItIs(): void
    {
        self::assertNull($this->withoutAnyCooldown()->coolDownAfter($this->codex(), 'stream disconnected before completion: '.self::USAGE_LIMIT, $this->jobStart()));
    }

    public function testTheSameTextFromAnotherProvidersAccountLeavesItAsItIs(): void
    {
        self::assertNull($this->withoutAnyCooldown()->coolDownAfter(new Account(Provider::ClaudeCode, 'team'), self::USAGE_LIMIT, $this->jobStart()));
    }

    public function testTheRefreshTargetIsTheOneTheTokenRefreshConnectsTo(): void
    {
        self::assertSame(CodexTokenRefresh::connectTarget(), $this->withoutAnyCooldown()->refreshTarget());
    }

    private function codex(): Account
    {
        return new Account(Provider::Codex, 'team');
    }

    private function jobStart(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24T09:50:00Z');
    }

    private function windows(string ...$accounts): AccountWindowsOnAClock
    {
        return new AccountWindowsOnAClock(new MockClock('2026-12-24 10:00:00'), [Provider::Codex->value => array_values($accounts)]);
    }

    private function withoutAnyCooldown(): CodexCliAccountErrors
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method('coolDownUntilPlanResets');
        $cooldowns->expects(self::never())->method('coolDownRejected');
        $cooldowns->expects(self::never())->method('coolDown');

        return new CodexCliAccountErrors($cooldowns, new NullLogger());
    }
}
