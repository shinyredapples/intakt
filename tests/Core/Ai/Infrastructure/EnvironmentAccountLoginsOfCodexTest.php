<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CodexAccountFailure;
use Intakt\Core\Ai\Infrastructure\CodexLogin;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\LoginPick;
use Intakt\Core\Ai\Infrastructure\LoginReading;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Apart from the Claude Code tests, because a Codex login comes from the kept auth.json files, refreshed and copied as for a call in the app's own process, and not from variables.
#[CoversClass(EnvironmentAccountLogins::class)]
#[CoversClass(LoginPick::class)]
#[CoversClass(CodexLogins::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(CodexAccountFailure::class)]
#[UsesClass(CodexLogin::class)]
#[UsesClass(CodexTokenRefresh::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(LoginReading::class)]
#[UsesClass(NoAccountEnabled::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(MeasuredRoomRanking::class)]
final class EnvironmentAccountLoginsOfCodexTest extends TestCase
{
    private const string NOW = '2026-11-02 12:00:00';

    private const string RECENT = '2026-11-01T00:00:00Z';

    private string $root = '';

    private MockClock $clock;

    private AccountWindowsOnAClock $cooldowns;

    private MockHttpClient $tokenEndpoint;

    public function testTheFirstEnabledAccountWithAKeptLoginGetsTheCopyOfThatLogin(): void
    {
        $this->keptLoginOf('team', self::RECENT);

        $login = $this->logins()->codex();

        self::assertSame('codex.team', $login->account->key());
        self::assertSame(CodexLoginTest::json(self::RECENT), $login->token());
        self::assertSame($login->token(), (string) file_get_contents($this->root.'/homes/team/auth.json'));
        self::assertSame(0o400, fileperms($this->root.'/homes/team/auth.json') & 0o777);
    }

    public function testAnAccountThatCoolsDownIsPassedOver(): void
    {
        $this->keptLoginOf('default', self::RECENT);
        $this->keptLoginOf('team', self::RECENT);
        $this->cooldowns->coolDown(new Account(Provider::Codex, 'default'), 60);

        self::assertSame('codex.team', $this->logins()->codex()->account->key());
    }

    public function testAnAccountACallMayNotUseIsPassedOver(): void
    {
        $this->keptLoginOf('default', self::RECENT);
        $this->keptLoginOf('team', self::RECENT);

        self::assertSame('codex.team', $this->logins()->codex('codex.default')->account->key());
    }

    public function testTheOnlyKeptLoginACallMayNotUseIsAWaitAndNoMissingLogin(): void
    {
        $this->keptLoginOf('team', self::RECENT);

        $this->expectException(EveryAccountCoolingDown::class);

        $this->logins()->codex('codex.team');
    }

    public function testACallThatMustAvoidAnAccountWaitsWhenNoAccountHasAKeptLogin(): void
    {
        $this->expectException(EveryAccountCoolingDown::class);

        $this->logins()->codex('codex.default');
    }

    public function testEveryAccountCoolingDownGivesNoLogin(): void
    {
        $this->keptLoginOf('team', self::RECENT);
        $this->cooldowns->coolDown(new Account(Provider::Codex, 'team'), 60);

        $this->expectException(EveryAccountCoolingDown::class);

        $this->logins()->codex();
    }

    public function testNoEnabledAccountWithAKeptLoginGivesNoLogin(): void
    {
        $this->expectException(NoAccountEnabled::class);

        $this->logins()->codex();
    }

    public function testARefusedRefreshTakesTheAccountOutAsInTheAppsOwnProcess(): void
    {
        $this->keptLoginOf('team', '2026-10-01T00:00:00Z');
        $this->tokenEndpoint = new MockHttpClient(new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 401]));

        try {
            $this->logins()->codex();
            self::fail('A login whose refresh was refused was handed over.');
        } catch (AuthenticationException) {
        }

        self::assertTrue($this->cooldowns->isRejected(new Account(Provider::Codex, 'team')));
    }

    public function testAnExpiredLoginIsRefreshedForTheSameAccountThoughAnotherWouldBePickedFirst(): void
    {
        $this->keptLoginOf('default', self::RECENT);
        $this->keptLoginOf('team', self::RECENT);
        $this->tokenEndpoint = new MockHttpClient(new JsonMockResponse(['access_token' => 'access-2']));

        $login = $this->logins()->codexRefreshed(new AccountLogin(new Account(Provider::Codex, 'team'), CodexLoginTest::json(self::RECENT)));

        self::assertSame('codex.team', $login->account->key());
        self::assertStringContainsString('access-2', $login->token());
        self::assertSame(1, $this->tokenEndpoint->getRequestsCount());
    }

    public function testARefusedRefreshAfterAnExpiryTakesTheAccountOut(): void
    {
        $this->keptLoginOf('team', self::RECENT);
        $this->tokenEndpoint = new MockHttpClient(new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 401]));

        try {
            $this->logins()->codexRefreshed(new AccountLogin(new Account(Provider::Codex, 'team'), CodexLoginTest::json(self::RECENT)));
            self::fail('A login whose refresh was refused was handed over.');
        } catch (AuthenticationException) {
        }

        self::assertTrue($this->cooldowns->isRejected(new Account(Provider::Codex, 'team')));
    }

    public function testALoginOfAnotherProviderIsNeverRefreshedAsACodexLogin(): void
    {
        $this->keptLoginOf('team', self::RECENT);

        try {
            $this->logins()->codexRefreshed(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), CodexLoginTest::json(self::RECENT)));
            self::fail('A Claude Code login was refreshed as a Codex login.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(0, $this->tokenEndpoint->getRequestsCount());
    }

    // Shared with the tests of Claude Code's logins, because they never reach a Codex login and still have to build one.
    public static function withoutCodexLogins(ClockInterface $clock): CodexLogins
    {
        return new CodexLogins(sys_get_temp_dir().'/intakt-no-codex-logins', new CodexTokenRefresh(new MockHttpClient(), $clock), new LockFactory(new InMemoryStore()));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-codex-job-logins-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock(self::NOW, 'UTC');
        $this->cooldowns = new AccountWindowsOnAClock($this->clock, ['codex' => ['default', 'team']]);
        $this->tokenEndpoint = new MockHttpClient();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function keptLoginOf(string $account, string $lastRefresh): void
    {
        new Filesystem()->dumpFile($this->root.'/logins/'.$account.'/auth.json', CodexLoginTest::json($lastRefresh));
    }

    private function logins(): EnvironmentAccountLogins
    {
        $enabled = self::createStub(EnabledAccounts::class);
        $enabled->method('of')->willReturnCallback(static fn (Provider $provider): array => Provider::Codex === $provider ? [new Account(Provider::Codex, 'default'), new Account(Provider::Codex, 'team')] : []);
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard(new ReadingsInMemory($this->clock), $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), new PicksInMemory(), $this->clock);
        $codexLogins = new CodexLogins($this->root, new CodexTokenRefresh($this->tokenEndpoint, $this->clock), new LockFactory(new InMemoryStore()));

        return new EnvironmentAccountLogins([], $this->cooldowns, $ranking, $this->clock, $enabled, $codexLogins, new NullLogger());
    }
}
