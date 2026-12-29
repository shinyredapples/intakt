<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexLoginUnusable;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\LoginPick;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// The login a build goes on with after a limit, over the real ranking and the kept Codex files; both providers have a `default` and a `team` account, because their names must never be taken for each other.
#[CoversClass(EnvironmentAccountLogins::class)]
#[CoversClass(LoginPick::class)]
#[CoversClass(CoolingAccounts::class)]
#[UsesClass(MeasuredRoomRanking::class)]
final class FirstFreeLoginOfSeveralProvidersTest extends TestCase
{
    private const array BOTH = [Provider::ClaudeCode, Provider::Codex];

    private const string RECENT = '2026-11-01T00:00:00Z';

    private const string DUE = '2026-10-01T00:00:00Z';

    private string $root = '';

    private MockClock $clock;

    private AccountWindowsOnAClock $cooldowns;

    private ReadingsInMemory $readings;

    private PicksInMemory $picks;

    private MockHttpClient $tokenEndpoint;

    private PersistingStoreInterface $locks;

    private LoggerInterface $logger;

    /**
     * @param list<Provider> $providers
     */
    #[TestWith([[Provider::ClaudeCode, Provider::Codex]], 'the limited vendor listed first')]
    #[TestWith([[Provider::Codex, Provider::ClaudeCode]], 'the other vendor listed first')]
    public function testTheAccountWhoseWindowResetsFirstIsTakenWhateverItsVendor(array $providers): void
    {
        $this->measure('claude_code.team', 10.0, '+4 days');
        $this->measure('codex.default', 10.0, '+2 days');
        $this->measure('codex.team', 10.0, '+1 hour');

        self::assertSame('codex.team', $this->takenFrom($providers));

        $this->measure('claude_code.team', 10.0, '+30 minutes');

        self::assertSame('claude_code.team', $this->takenFrom($providers));
    }

    /**
     * @param list<Provider> $providers
     */
    #[TestWith([[Provider::ClaudeCode, Provider::Codex], 'claude_code.team'], 'Claude Code first')]
    #[TestWith([[Provider::Codex, Provider::ClaudeCode], 'codex.default'], 'Codex first')]
    public function testAccountsTheRankingHoldsEqualGoByTheOrderOfTheProvidersAndThenTheOwners(array $providers, string $taken): void
    {
        self::assertSame($taken, $this->takenFrom($providers));
    }

    public function testACooldownOfOneVendorsAccountLeavesTheOtherVendorsAccountOfThatNameFree(): void
    {
        $this->cool('claude_code.default');
        $this->cool('claude_code.team');

        self::assertSame('codex.default', $this->takenFrom(self::BOTH));
        self::assertSame(['claude_code.default', 'claude_code.team'], $this->lastLeftOut());
    }

    public function testAnAccountAtItsCeilingIsPassedOverForAnotherVendorsAccount(): void
    {
        $this->measure('claude_code.team', 95.0, '+1 hour');

        self::assertSame('codex.default', $this->takenFrom(self::BOTH));
        self::assertSame(['claude_code.team'], $this->lastLeftOut());
    }

    public function testAFreeAccountOfAProviderNotAskedForIsNeverTaken(): void
    {
        $this->cool('claude_code.team');

        self::assertNull($this->takenFrom([Provider::ClaudeCode]));
        self::assertNull($this->takenFrom([]));
        self::assertNull($this->takenFrom([Provider::Anthropic]));
    }

    public function testNoFreeAccountOfAnyProviderGivesNoLoginAndRecordsWhy(): void
    {
        foreach (['claude_code.default', 'claude_code.team', 'codex.default', 'codex.team'] as $account) {
            $this->cool($account);
        }

        self::assertNull($this->takenFrom(self::BOTH));
        self::assertNull(array_last($this->picks->recorded)?->picked);
        self::assertSame(['claude_code.default', 'claude_code.team', 'codex.default', 'codex.team'], $this->lastLeftOut());
    }

    public function testACooldownThatLandsWhileThePickIsRecordedGivesTheLoginOfTheNextAccount(): void
    {
        $ranking = new RankingWithAChangeInside($this->ranking(), fn () => $this->cool('claude_code.team'), null);

        self::assertSame('codex.default', $this->logins(ranking: $ranking)->firstFreeOf(self::BOTH, 'claude_code.default')?->account->key());
    }

    public function testAnAccountWhoseRefreshIsRefusedIsTakenOutAndTheNextOneTaken(): void
    {
        $this->cool('claude_code.team');
        $this->keepCodexLogin('default', self::DUE);
        $this->tokenEndpoint = new MockHttpClient(new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 401]));

        self::assertSame('codex.team', $this->takenFrom(self::BOTH));
        self::assertTrue($this->cooldowns->isRejected(new Account(Provider::Codex, 'default')));
        self::assertSame(['claude_code.team', 'codex.default'], $this->lastLeftOut());
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[TestWith([['error' => 'unavailable'], 503], 'a server error')]
    #[TestWith([['error' => 'invalid_request'], 400], 'a refused request')]
    #[TestWith([['token_type' => 'bearer'], 200], 'an answer without an access token')]
    #[TestWith([[], 0], 'no answer at all')]
    public function testAnAccountWhoseLoginCannotBeRefreshedNowIsPassedOverForAnotherVendorsAccount(array $answer, int $status): void
    {
        $this->measure('codex.default', 10.0, '+1 hour');
        $this->keepCodexLogin('default', self::DUE);
        $this->tokenEndpoint = new MockHttpClient(0 === $status ? new MockResponse(info: ['error' => 'timed out']) : new JsonMockResponse($answer, ['http_code' => $status]));

        $this->expectThePassedOverLogged(1, CodexLoginUnusable::class);

        self::assertSame('claude_code.team', $this->takenFrom(self::BOTH));
        self::assertSame(1, $this->tokenEndpoint->getRequestsCount());
        self::assertFalse($this->cooldowns->isCoolingDown(new Account(Provider::Codex, 'default')), 'the next build may find it well again');
    }

    public function testAnAccountWhoseLoginCannotBeLockedIsPassedOver(): void
    {
        $this->measure('codex.default', 10.0, '+1 hour');
        $this->locks = self::createStub(PersistingStoreInterface::class);
        $this->locks->method('save')->willThrowException(new LockStorageException('the lock store is down'));

        $this->expectThePassedOverLogged(1, LockAcquiringException::class);

        self::assertSame('claude_code.team', $this->takenFrom(self::BOTH));
    }

    public function testAnAccountWhoseLoginCannotBeCopiedIsPassedOver(): void
    {
        $this->measure('codex.default', 10.0, '+1 hour');
        new Filesystem()->dumpFile($this->root.'/homes', 'a file where the folder of the copies belongs');

        $this->expectThePassedOverLogged(1, IOException::class);

        self::assertSame('claude_code.team', $this->takenFrom(self::BOTH));
    }

    public function testNoAccountWhoseLoginCanBeHandedOverGivesNoLoginAfterOneTryEach(): void
    {
        $this->keepCodexLogin('default', self::DUE);
        $this->keepCodexLogin('team', self::DUE);
        $this->tokenEndpoint = new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse(['error' => 'unavailable'], ['http_code' => 503]));

        $this->expectThePassedOverLogged(2, CodexLoginUnusable::class);

        self::assertNull($this->takenFrom([Provider::Codex]));
        self::assertSame(2, $this->tokenEndpoint->getRequestsCount());
    }

    public function testRefusedRefreshesWhoseCooldownsAreNotKeptEndAfterOneTryPerAccount(): void
    {
        $this->keepCodexLogin('default', self::DUE);
        $this->keepCodexLogin('team', self::DUE);
        $this->tokenEndpoint = new MockHttpClient(static fn (): JsonMockResponse => new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 401]));

        self::assertNull($this->logins(self::createStub(AccountCooldowns::class))->firstFreeOf([Provider::Codex], 'claude_code.default'));
        self::assertSame(2, $this->tokenEndpoint->getRequestsCount());
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-pooled-logins-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock('2026-11-02 12:00:00', 'UTC');
        $this->cooldowns = new AccountWindowsOnAClock($this->clock, ['claude_code' => ['default', 'team'], 'codex' => ['default', 'team']]);
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
        $this->tokenEndpoint = new MockHttpClient();
        $this->locks = new InMemoryStore();
        $this->logger = new NullLogger();
        $this->keepCodexLogin('default', self::RECENT);
        $this->keepCodexLogin('team', self::RECENT);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function measure(string $key, float $usedPercent, string $reset): void
    {
        $this->readings->record(new WindowReading($this->accountOf($key), UsageWindow::Weekly, new Usage($usedPercent, $this->clock->now()->modify($reset))));
    }

    /**
     * @param class-string<Throwable> $failure
     */
    private function expectThePassedOverLogged(int $times, string $failure): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::exactly($times))->method('error')->with(self::stringContains('{account}'), self::callback(static fn (array $context): bool => in_array($context['account'] ?? null, ['codex.default', 'codex.team'], true) && $context['exception'] instanceof $failure));
    }

    // Never claude_code.default, because it stands for the account that has just met its limit.
    /**
     * @param list<Provider> $providers
     */
    private function takenFrom(array $providers): ?string
    {
        return $this->logins()->firstFreeOf($providers, 'claude_code.default')?->account->key();
    }

    private function cool(string $key): void
    {
        $this->cooldowns->coolDown($this->accountOf($key), 3600);
    }

    /**
     * @return list<string>
     */
    private function lastLeftOut(): array
    {
        return array_map(static fn (LeftOutAccount $left): string => $left->account->key(), array_last($this->picks->recorded)->leftOut ?? []);
    }

    private function ranking(): MeasuredRoomRanking
    {
        return new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);
    }

    private function logins(?AccountCooldowns $cooldowns = null, ?AccountRanking $ranking = null): EnvironmentAccountLogins
    {
        $enabled = self::createStub(EnabledAccounts::class);
        $enabled->method('of')->willReturnCallback(static fn (Provider $provider): array => [new Account($provider, 'default'), new Account($provider, 'team')]);
        $codexLogins = new CodexLogins($this->root, new CodexTokenRefresh($this->tokenEndpoint, $this->clock), new LockFactory($this->locks));

        return new EnvironmentAccountLogins(['default' => 'PLANT-first', 'team' => 'PLANT-second'], $cooldowns ?? $this->cooldowns, $ranking ?? $this->ranking(), $this->clock, $enabled, $codexLogins, $this->logger);
    }

    private function accountOf(string $key): Account
    {
        [$provider, $name] = explode('.', $key);

        return new Account(Provider::from($provider), $name);
    }

    private function keepCodexLogin(string $account, string $lastRefresh): void
    {
        new Filesystem()->dumpFile($this->root.'/logins/'.$account.'/auth.json', CodexLoginTest::json($lastRefresh));
    }
}
