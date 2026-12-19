<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\CodexAccountFailure;
use Intakt\Core\Ai\Infrastructure\CodexCliAccountErrors;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(CodexCliAccountErrors::class)]
#[UsesClass(CodexAccountFailure::class)]
#[UsesClass(Account::class)]
#[UsesClass(CodexTokenRefresh::class)]
final class CodexCliAccountErrorsTest extends TestCase
{
    private const string USAGE_LIMIT = 'You\'ve hit your usage limit. Upgrade to Pro or try again in 3 days.';

    public function testASpentPlanWaitsForThePlansMeasuredReset(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::once())->method('coolDownUntilPlanResets')->with($this->codex());
        $cooldowns->expects(self::never())->method('coolDownRejected');

        self::assertTrue(new CodexCliAccountErrors($cooldowns, new NullLogger())->coolDownAfter($this->codex(), self::USAGE_LIMIT));
    }

    public function testALostLoginTakesTheAccountOut(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::once())->method('coolDownRejected')->with($this->codex());

        self::assertTrue(new CodexCliAccountErrors($cooldowns, new NullLogger())->coolDownAfter($this->codex(), 'Your access token could not be refreshed because your refresh token was already used.'));
    }

    public function testAnErrorThatIsNoAccountErrorLeavesTheAccountAsItIs(): void
    {
        self::assertFalse($this->withoutAnyCooldown()->coolDownAfter($this->codex(), 'stream disconnected before completion: '.self::USAGE_LIMIT));
    }

    public function testTheSameTextFromAnotherProvidersAccountLeavesItAsItIs(): void
    {
        self::assertFalse($this->withoutAnyCooldown()->coolDownAfter(new Account(Provider::ClaudeCode, 'team'), self::USAGE_LIMIT));
    }

    public function testTheRefreshTargetIsTheOneTheTokenRefreshConnectsTo(): void
    {
        self::assertSame(CodexTokenRefresh::connectTarget(), $this->withoutAnyCooldown()->refreshTarget());
    }

    private function codex(): Account
    {
        return new Account(Provider::Codex, 'team');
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
