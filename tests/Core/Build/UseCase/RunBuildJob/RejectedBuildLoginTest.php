<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Build\UseCase\RunBuildJob\RejectedBuildLogin;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use UnexpectedValueException;

#[CoversClass(RejectedBuildLogin::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobResult::class)]
final class RejectedBuildLoginTest extends TestCase
{
    public function testTheAccountOfARejectedLoginIsTakenOut(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::once())->method('coolDownRejected')->with(new Account(Provider::ClaudeCode, 'team'));

        new RejectedBuildLogin($cooldowns, new NullLogger())->takeOutAfter($this->jobWithTheLogin(rejected: true), $this->login());
    }

    public function testALoginTheVendorTookKeepsItsAccount(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method('coolDownRejected');

        new RejectedBuildLogin($cooldowns, new NullLogger())->takeOutAfter($this->jobWithTheLogin(rejected: false), $this->login());
    }

    public function testACodexAccountStaysInBecauseItsTokenMayOnlyHaveExpired(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method('coolDownRejected');

        new RejectedBuildLogin($cooldowns, new NullLogger())->takeOutAfter($this->jobWithTheLogin(rejected: true), new AccountLogin(new Account(Provider::Codex, 'team'), 'PLANT-login'));
    }

    public function testAJobWithoutALoginTakesNoAccountOut(): void
    {
        $cooldowns = $this->createMock(AccountCooldowns::class);
        $cooldowns->expects(self::never())->method('coolDownRejected');

        new RejectedBuildLogin($cooldowns, new NullLogger())->takeOutAfter($this->jobWithTheLogin(rejected: true), null);
    }

    public function testACooldownThatCannotBeStoredIsLoggedWithoutTheLoginAndNotThrown(): void
    {
        $unwritten = new RuntimeException('The lock store is down.');
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownRejected')->willThrowException($unwritten);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('The account {account} was not taken out after a build whose login the vendor rejected.', ['account' => 'claude_code.team', 'exception' => $unwritten]);

        new RejectedBuildLogin($cooldowns, $logger)->takeOutAfter($this->jobWithTheLogin(rejected: true), $this->login());
    }

    public function testALoggerThatFailsTooIsNotThrownAndLeavesTheAccountAndItsClassInPhpsErrorLog(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownRejected')->willThrowException(new RuntimeException('The lock store is down.'));
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new UnexpectedValueException('text the logger would have redacted'));
        $rejectedLogin = new RejectedBuildLogin($cooldowns, $logger);

        $errorLog = $this->phpErrorLogDuring(fn () => $rejectedLogin->takeOutAfter($this->jobWithTheLogin(rejected: true), $this->login()));

        self::assertStringContainsString("Build's logger failed (UnexpectedValueException) while reporting: The account claude_code.team was not taken out after a build whose login the vendor rejected.", $errorLog);
        self::assertStringNotContainsString('text the logger would have redacted', $errorLog);
        self::assertStringNotContainsString('PLANT-login', $errorLog);
    }

    /**
     * @param callable(): mixed $work
     */
    private function phpErrorLogDuring(callable $work): string
    {
        $file = tempnam(sys_get_temp_dir(), 'build-error-log');
        self::assertIsString($file);
        $before = ini_set('error_log', $file);

        try {
            $work();

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }
    }

    private function jobWithTheLogin(bool $rejected): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 1), new JobOutput(), loginRejected: $rejected);
    }

    private function login(): AccountLogin
    {
        return new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'PLANT-login');
    }
}
