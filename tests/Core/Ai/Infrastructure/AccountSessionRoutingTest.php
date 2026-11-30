<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// On the native clock, because the cooldowns are RateLimiter windows, which read the system time themselves.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
#[CoversClass(AgentSession::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
final class AccountSessionRoutingTest extends TestCase
{
    private AccountCooldownWindows $cooldowns;

    /** @var array<string, AgentSession> */
    private array $given = [];

    public function testAResumeGoesToTheAccountThatHoldsItsSessionAheadOfTheOwnersOrder(): void
    {
        $this->accounts()->invoke('big', 'Review.', [AgentSession::OPTION => AgentSession::resuming('session-1', 'anthropic.team', static function (): void {})]);

        self::assertSame(['team'], array_keys($this->given));
        self::assertSame('session-1', $this->given['team']->resumedId);
    }

    public function testAResumeWhoseAccountCoolsDownStartsANewSessionOnTheNextAccountInsteadOfLosingTheOld(): void
    {
        $this->cooldowns->coolDown(new Account(Provider::Anthropic, 'team'), 300);

        $this->accounts()->invoke('big', 'Review.', [AgentSession::OPTION => AgentSession::resuming('session-1', 'anthropic.team', static function (): void {})]);

        self::assertFalse($this->given[Account::DEFAULT]->resumes());
        self::assertSame('anthropic.default', $this->given[Account::DEFAULT]->account);
    }

    public function testAFirstRunStoresItsSessionWithTheAccountItWentTo(): void
    {
        $stored = [];
        $session = AgentSession::startedInto(static function (string $id, ?string $account) use (&$stored): void {
            $stored = [$id, $account];
        });

        $this->accounts()->invoke('big', 'Review.', [AgentSession::OPTION => $session]);
        $this->given[Account::DEFAULT]->record('session-2');

        self::assertSame(['session-2', 'anthropic.default'], $stored);
    }

    protected function setUp(): void
    {
        $this->cooldowns = new AccountCooldownWindows(new ReadingsInMemory(new NativeClock()), new ArrayAdapter(), new LockFactory(new InMemoryStore()), new NativeClock(), new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::Anthropic->value => [Account::DEFAULT, 'team']]);
    }

    private function accounts(): AccountFailoverPlatform
    {
        return new AccountFailoverPlatform(Provider::Anthropic, [Account::DEFAULT => $this->seeing(Account::DEFAULT), 'team' => $this->seeing('team')], $this->cooldowns, new NativeClock(), new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());
    }

    private function seeing(string $name): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(function (string|Model $model, mixed $input, array $options) use ($name): DeferredResult {
            $session = $options[AgentSession::OPTION] ?? null;
            self::assertInstanceOf(AgentSession::class, $session);
            $this->given[$name] = $session;

            return MockPlatformFactory::createPlatform('answer')->invoke($model, 'Review.');
        });

        return $platform;
    }
}
