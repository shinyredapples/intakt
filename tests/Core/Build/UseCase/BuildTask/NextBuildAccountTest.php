<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Build\UseCase\BuildTask\NextBuildAccount;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildErrorLog;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use UnexpectedValueException;

#[CoversClass(NextBuildAccount::class)]
#[CoversClass(BuildErrorLog::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
final class NextBuildAccountTest extends TestCase
{
    private PicksInMemory $picks;

    private MockClock $clock;

    private LoggerInterface $logger;

    public function testTheNextPickedAccountIsTakenAndTheHandOffRecorded(): void
    {
        $next = $this->accounts($this->loginsGiving('team'))->after($this->login('default'), [Provider::ClaudeCode]);

        self::assertSame('PLANT-team', $next?->token());
        $handOff = $this->picks->handOffs[0];
        self::assertSame(['claude_code.default', HandOffCause::Limit, 'claude_code.team'], [$handOff->left->key(), $handOff->cause, $handOff->took->key()]);
        self::assertEquals($this->clock->now(), $handOff->at);
    }

    #[TestWith([Provider::ClaudeCode, Provider::Codex], 'from Claude Code to Codex')]
    #[TestWith([Provider::Codex, Provider::ClaudeCode], 'from Codex to Claude Code')]
    public function testALimitedBuildMovesToTheOtherVendorsAccountOfTheSameName(Provider $limited, Provider $other): void
    {
        $logins = $this->createMock(AccountLogins::class);
        $logins->expects(self::once())->method('firstFreeOf')->with([$limited, $other], $limited->value.'.default')->willReturn($this->login('default', $other));

        $next = $this->accounts($logins)->after($this->login('default', $limited), [$limited, $other]);

        self::assertSame($other, $next?->account->provider);
        self::assertSame([$limited->value.'.default', $other->value.'.default'], [$this->picks->handOffs[0]->left->key(), $this->picks->handOffs[0]->took->key()]);
    }

    public function testNoFreeAccountIsNoHandOff(): void
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('firstFreeOf')->willReturn(null);

        self::assertNull($this->accounts($logins)->after($this->login('default'), [Provider::ClaudeCode, Provider::Codex]));
        self::assertSame([], $this->picks->handOffs);
    }

    public function testTheLimitedAccountPickedAgainIsNoHandOff(): void
    {
        self::assertNull($this->accounts($this->loginsGiving('default'))->after($this->login('default'), [Provider::ClaudeCode]));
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

        $this->accounts($this->loginsGiving('team'), $cooldowns)->coolDown(new BuildJobOutcome(
            BuildVerdict::Built,
            login: $this->login('default'),
            limit: new AccountLimit(null === $reset ? null : $this->clock->now()->modify($reset), ''),
        ));
    }

    public function testAnAccountThatWasNotLimitedDoesNotCoolDown(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method(self::anything());

        $this->accounts($this->loginsGiving('team'), $cooldowns)->coolDown(new BuildJobOutcome(BuildVerdict::Built, login: $this->login('default')));
    }

    public function testAStoreThatFailsAtTheCooldownAndTheNextPickIsReportedAndNotThrownAlsoWhenTheLoggerFailsToo(): void
    {
        $down = new RuntimeException('PLANT-text');
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownUntilPlanResets')->willThrowException($down);
        $logins = self::createStub(AccountLogins::class);
        $logins->method('firstFreeOf')->willThrowException($down);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::exactly(2))->method('error')->with(self::stringStartsWith('Cooling {account} down'), ['account' => 'claude_code.default', 'exception' => $down])->willThrowException(new UnexpectedValueException('PLANT-text'));
        $accounts = $this->accounts($logins, $cooldowns);
        $file = (string) tempnam(sys_get_temp_dir(), 'build-error-log');
        $before = ini_set('error_log', $file);

        try {
            $accounts->coolDown(new BuildJobOutcome(
                BuildVerdict::NoCommits,
                login: $this->login('default'),
                limit: new AccountLimit(null, ''),
            ));
            self::assertNull($accounts->after($this->login('default'), [Provider::ClaudeCode]));
            $logged = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }

        self::assertSame(2, substr_count($logged, "Build's logger failed (UnexpectedValueException) while reporting: Cooling claude_code.default down"));
        self::assertStringNotContainsString('PLANT', $logged);
    }

    public function testTheNextLoginIsGivenWhenNeitherTheHandOffNorItsFailureCanBeRecorded(): void
    {
        $down = new RuntimeException('PLANT-text');
        $picks = self::createStub(AccountPicks::class);
        $picks->method('recordHandOff')->willThrowException($down);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringStartsWith('Recording that a build moved from {account} to {next} failed'), ['account' => 'claude_code.default', 'next' => 'claude_code.team', 'exception' => $down])->willThrowException(new UnexpectedValueException('PLANT-text'));
        $accounts = new NextBuildAccount($this->loginsGiving('team'), self::createStub(AccountCooldowns::class), $picks, $this->clock, $logger);
        $file = (string) tempnam(sys_get_temp_dir(), 'build-error-log');
        $before = ini_set('error_log', $file);

        try {
            $next = $accounts->after($this->login('default'), [Provider::ClaudeCode]);
            $logged = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }

        self::assertSame('PLANT-team', $next?->token());
        self::assertStringContainsString("Build's logger failed (UnexpectedValueException) while reporting: Recording that a build moved from claude_code.default to claude_code.team failed", $logged);
        self::assertStringNotContainsString('PLANT', $logged);
    }

    public function testACodexAccountThatCannotBeTakenOutAfterASecondRejectionIsReportedAndNotThrown(): void
    {
        $down = new RuntimeException('PLANT-text');
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownRejected')->willThrowException($down);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error')->with(self::stringContains('rejected its fresh login'), ['account' => 'codex.default', 'exception' => $down]);

        $this->accounts(self::createStub(AccountLogins::class), $cooldowns)->takeOutWhenRejectedAgain(new BuildJobOutcome(
            BuildVerdict::NoCommits,
            login: new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'PLANT-file'),
            loginRejected: true,
        ));
    }

    public function testARejectedClaudeCodeLoginIsNeverRefreshed(): void
    {
        $logins = $this->createMock(AccountLogins::class);
        $logins->expects(self::never())->method('codexRefreshed');

        self::assertNull($this->accounts($logins)->refreshedAfter(new BuildJobOutcome(
            BuildVerdict::NoCommits,
            login: $this->login('default'),
            loginRejected: true,
        )));
    }

    protected function setUp(): void
    {
        $this->picks = new PicksInMemory();
        $this->clock = new MockClock('2026-12-26 10:00:00 UTC');
        $this->logger = new NullLogger();
    }

    private function loginsGiving(string $name): AccountLogins
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('firstFreeOf')->willReturn($this->login($name));

        return $logins;
    }

    private function accounts(AccountLogins $logins, ?AccountCooldowns $cooldowns = null): NextBuildAccount
    {
        return new NextBuildAccount($logins, $cooldowns ?? self::createStub(AccountCooldowns::class), $this->picks, $this->clock, $this->logger);
    }

    private function login(string $name, Provider $provider = Provider::ClaudeCode): AccountLogin
    {
        return new AccountLogin(new Account($provider, $name), 'PLANT-'.$name);
    }
}
