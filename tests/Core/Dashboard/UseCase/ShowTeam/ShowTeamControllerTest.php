<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowTeam;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountCredentials;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Contract\TierReason;
use Intakt\Core\Dashboard\UseCase\ShowTeam\AccountState;
use Intakt\Core\Dashboard\UseCase\ShowTeam\AccountWindow;
use Intakt\Core\Dashboard\UseCase\ShowTeam\LedgerAccountSpend;
use Intakt\Core\Dashboard\UseCase\ShowTeam\PaidSpend;
use Intakt\Core\Dashboard\UseCase\ShowTeam\ShowTeamController;
use Intakt\Core\Dashboard\UseCase\ShowTeam\Team;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamAccount;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamRole;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamRoster;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\PanelNotConfigured;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardPageTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ShowTeamController::class)]
#[CoversClass(Team::class)]
#[CoversClass(AccountState::class)]
#[UsesClass(TeamRoster::class)]
#[UsesClass(TeamAccount::class)]
#[UsesClass(TeamRole::class)]
#[UsesClass(Account::class)]
#[UsesClass(TierChoice::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(ProjectNames::class)]
#[UsesClass(BuildFacts::class)]
#[UsesClass(Paths::class)]
#[UsesClass(AccountWindow::class)]
#[UsesClass(LedgerAccountSpend::class)]
#[UsesClass(ConfiguredPrices::class)]
#[UsesClass(PaidSpend::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(WindowReading::class)]
final class ShowTeamControllerTest extends DashboardPageTestCase
{
    // Empty unless a test records usage, because most tests show no spend.
    private ?UsageLedger $usage = null;

    public function testTheTeamPageListsEveryAccountOnceWithItsKindStateAndRoles(): void
    {
        $this->givenAccounts([Provider::ClaudeCode->value => ['default'], Provider::Anthropic->value => ['overflow']]);

        $page = $this->browser->request('GET', '/team');

        self::assertResponseIsSuccessful();
        self::assertSame(['overflow', 'default'], $page->filter('.acct .acct-name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame(['API key, anthropic', 'Subscription, claude_code'], $page->filter('.acct .acct-kind')->each(static fn (Crawler $kind): string => $kind->text()));
        self::assertSame(['Ready', 'Ready'], $page->filter('.acct .chip')->each(static fn (Crawler $state): string => $state->text()));
        self::assertSame(
            ['Serves: Developer (the build runtime cannot run it)', 'Serves: Developer'],
            $page->filter('.acct .acct-roles')->each(static fn (Crawler $roles): string => $roles->text()),
        );
    }

    public function testTheRolesBesideTheAccountsNameTheAccountsEachRoleRunsOnByTheirOwnNames(): void
    {
        $this->givenAccounts([Provider::ClaudeCode->value => ['default', 'home'], Provider::Anthropic->value => ['overflow']]);

        $roles = $this->browser->request('GET', '/team')->filter('.side .role');

        self::assertSame(['Developer'], $roles->filter('h3')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame(
            ['overflow (the build runtime cannot run it)', 'default', 'home'],
            $roles->filter('.meta span')->each(static fn (Crawler $account): string => $account->text()),
        );
    }

    public function testRoleHoldersThatShareANameAreToldApartByTheirProvider(): void
    {
        $this->givenAccounts([Provider::ClaudeCode->value => ['default'], Provider::Anthropic->value => ['default']]);

        self::assertSame(
            ['default (anthropic) (the build runtime cannot run it)', 'default (claude_code)'],
            $this->browser->request('GET', '/team')->filter('.side .role .meta span')->each(static fn (Crawler $account): string => $account->text()),
        );
    }

    public function testAnAccountNoRoleUsesSaysItServesNoRole(): void
    {
        $this->givenAccounts([Provider::Codex->value => ['default']]);

        $page = $this->browser->request('GET', '/team');

        self::assertSame('Serves no role.', $page->filter('.acct .acct-roles')->text());
        self::assertSame('No account serves a role yet.', $page->filter('.side .none')->text());
    }

    public function testAnInstallWithoutAccountsSaysSo(): void
    {
        $this->givenAccounts([]);

        $page = $this->browser->request('GET', '/team');

        self::assertCount(0, $page->filter('.acct'));
        self::assertSame('No account is listed.', $page->filter('#accounts-h + .none')->text());
    }

    public function testEachStateShowsInWordsWithItsDot(): void
    {
        $this->givenAccounts(
            [Provider::Codex->value => ['ready', 'cooling', 'rejected', 'nokey']],
            ['codex.nokey' => AccountState::NoKey, 'codex.cooling' => AccountState::CoolingDown, 'codex.rejected' => AccountState::Rejected],
        );

        $chips = $this->browser->request('GET', '/team')->filter('.acct .chip');

        self::assertSame(['Ready', 'Cooling down', 'Key rejected', 'No key set'], $chips->each(static fn (Crawler $chip): string => $chip->text()));
        self::assertSame(['dot ok', 'dot idle', 'dot broken', 'dot idle'], $chips->filter('.dot')->each(static fn (Crawler $dot): string => (string) $dot->attr('class')));
    }

    public function testAMeasuredWindowShowsAsABarOfItsUsedShareWithoutItsResetTime(): void
    {
        $readings = new ReadingsInMemory(new MockClock('2026-11-25T12:00:00Z'));
        self::assertSame(ReadingOutcome::Recorded, $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'default'), UsageWindow::FiveHour, new Usage(46.0, new DateTimeImmutable('2026-11-25T14:00:00Z')))));
        $this->givenAccounts([Provider::ClaudeCode->value => ['default']], [], $readings);

        $page = $this->browser->request('GET', '/team');
        $window = $page->filter('.acct .window');

        self::assertSame('Five-hour window', $window->filter('.wl strong')->text());
        self::assertSame('46% used, measured just now', $window->filter('.wl .reset')->text());
        self::assertSame('width: 46%', $window->filter('.bar .used')->attr('style'));
        self::assertSame('Used 46%', $window->filter('.bar')->attr('aria-label'));
        self::assertStringNotContainsString('14:00', $page->filter('main')->text());
        self::assertStringNotContainsStringIgnoringCase('resets', $page->filter('main')->text());
        self::assertStringNotContainsStringIgnoringCase('ceiling', $page->filter('main')->text());
    }

    public function testASubscriptionWithoutAMeasuredWindowSaysSoAndShowsNoBar(): void
    {
        $this->givenAccounts([Provider::ClaudeCode->value => ['default']]);

        $page = $this->browser->request('GET', '/team');

        self::assertCount(0, $page->filter('.window, .bar, .acct-spend'));
        self::assertSame('No window measured yet.', $page->filter('.acct .acct-windows')->text());
    }

    public function testAnApiKeyShowsItsPaidSpendOfTodayAndThisWeek(): void
    {
        $this->givenAccounts([Provider::Anthropic->value => ['overflow']]);

        self::assertSame(
            'Paid API spend: today 0.0000 USD, this week 0.0000 USD',
            $this->browser->request('GET', '/team')->filter('.acct .acct-spend')->text(),
        );
    }

    public function testAPricedTodayIsMarkedAsAnEstimateWhenTheWeekIsUnknown(): void
    {
        $usage = new UsageLedger()
            ->recordedAt('2026-11-24T10:00:00Z', ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'model' => 'big'])
            ->recordedAt('2026-11-24T10:01:00Z', ['call' => 'c1', 'phase' => 'settled', 'usages' => [$this->usage(null)]])
            ->recordedAt('2026-11-25T10:00:00Z', ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'model' => 'big'])
            ->recordedAt('2026-11-25T10:01:00Z', ['call' => 'c2', 'phase' => 'settled', 'usages' => [$this->usage(10_000)]]);
        $this->usage = $usage;
        $this->givenAccounts([Provider::Anthropic->value => ['overflow']]);

        self::assertSame(
            'Paid API spend: today 0.4500 USD (estimated, prices of 2026-11-01), this week unknown',
            $this->browser->request('GET', '/team')->filter('.acct .acct-spend')->text(),
        );
    }

    public function testTheTeamPageMarksTeamAsTheCurrentRailEntry(): void
    {
        $this->givenAccounts([]);

        $page = $this->browser->request('GET', '/team');

        self::assertSame(['team'], $page->filter('.rail .nav[aria-current="page"]')->each(static fn (Crawler $item): string => (string) $item->attr('data-k')));
        self::assertCount(0, $page->filter('#more a[aria-current="page"]'));
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(?int $completion): array
    {
        return ['account' => 'anthropic.overflow', 'model' => 'big', 'prompt' => 100_000, 'completion' => $completion, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => null, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];
    }

    /**
     * @param array<string, list<string>> $accounts
     * @param array<string, AccountState> $states
     */
    // States are keyed by the account key, and an account not named is ready, because most tests need only ready accounts.
    private function givenAccounts(array $accounts, array $states = [], ?ReadingsInMemory $readings = null): void
    {
        $clock = new MockClock('2026-11-25T12:00:00Z');
        $listed = self::createStub(ListedAccounts::class);
        $listed->method('of')->willReturnCallback(static fn (Provider $provider): array => array_map(static fn (string $name): Account => new Account($provider, $name), $accounts[$provider->value] ?? []));
        $credentials = self::createStub(AccountCredentials::class);
        $credentials->method('areSet')->willReturnCallback(static fn (Account $account): bool => AccountState::NoKey !== ($states[$account->key()] ?? null));
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => AccountState::Rejected === ($states[$account->key()] ?? null));
        // Rejected counts as cooling down too, because the cooldown windows report a rejected key as cooling down.
        $cooldowns->method('isCoolingDown')->willReturnCallback(static fn (Account $account): bool => in_array($states[$account->key()] ?? null, [AccountState::CoolingDown, AccountState::Rejected], true));
        $routing = self::createStub(BuildRouting::class);
        $routing->method('tierFor')->willReturnCallback(static fn (string $project, BuildFacts $facts): TierChoice => EscalationOutcome::Confirmed === $facts->escalation ? new TierChoice(Tier::Strong, TierReason::ConfirmedEscalation) : new TierChoice(Tier::Standard, TierReason::Default));
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames('alpha'));
        $tiers->method('configured')->willReturnCallback(static fn (string $project, Tier $tier): ResolvedModel => new ResolvedModel(Tier::Strong === $tier ? Provider::Anthropic : Provider::ClaudeCode, 'model'));
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willThrowException(new PanelNotConfigured('alpha'));

        self::getContainer()->set(TeamRoster::class, new TeamRoster($listed, $credentials, $cooldowns, $routing, $tiers, $panels, new PicksInMemory(), $readings ?? new ReadingsInMemory($clock), UsageLedger::spendOf($this->usage ?? new UsageLedger(), $clock)));
    }
}
