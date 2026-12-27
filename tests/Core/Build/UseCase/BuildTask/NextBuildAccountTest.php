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
use Intakt\Core\Build\UseCase\BuildTask\NextBuildAccount;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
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
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
final class NextBuildAccountTest extends TestCase
{
    private PicksInMemory $picks;

    private MockClock $clock;

    private LoggerInterface $logger;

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

    public function testAStoreThatFailsAtTheCooldownAndAtTheNextPickIsLoggedAndNotThrown(): void
    {
        $down = new RuntimeException('The lock store is down.');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::exactly(2))->method('error')->with(self::stringStartsWith('The cooldown of {account}'), ['account' => 'claude_code.default', 'exception' => $down]);

        self::assertNull($this->nextWhileTheStoreFailsWith($down));
    }

    public function testALoggerThatFailsTooLeavesOnlyTheAccountAndItsClassInPhpsErrorLog(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->logger->method('error')->willThrowException(new UnexpectedValueException('PLANT-text'));
        $file = (string) tempnam(sys_get_temp_dir(), 'build-error-log');
        $before = ini_set('error_log', $file);

        try {
            self::assertNull($this->nextWhileTheStoreFailsWith(new RuntimeException('PLANT-text')));
            $logged = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }

        self::assertSame(2, substr_count($logged, "Build's logger failed (UnexpectedValueException) while reporting: The cooldown of claude_code.default"));
        self::assertStringNotContainsString('PLANT', $logged);
    }

    protected function setUp(): void
    {
        $this->picks = new PicksInMemory();
        $this->clock = new MockClock('2026-12-26 10:00:00 UTC');
        $this->logger = new NullLogger();
    }

    private function nextWhileTheStoreFailsWith(RuntimeException $down): ?AccountLogin
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownUntilPlanResets')->willThrowException($down);
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willThrowException($down);
        $accounts = $this->accounts($logins, $cooldowns);
        $accounts->coolDown(new BuildJobOutcome(BuildVerdict::NoCommits, login: $this->login('default'), limit: new AccountLimit(null, '')));

        return $accounts->after($this->login('default'));
    }

    private function loginsGiving(string $name): AccountLogins
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn($this->login($name));

        return $logins;
    }

    private function accounts(AccountLogins $logins, ?AccountCooldowns $cooldowns = null): NextBuildAccount
    {
        return new NextBuildAccount($logins, $cooldowns ?? self::createStub(AccountCooldowns::class), $this->picks, $this->clock, $this->logger);
    }

    private function login(string $name): AccountLogin
    {
        return new AccountLogin(new Account(Provider::ClaudeCode, $name), 'PLANT-'.$name);
    }
}
