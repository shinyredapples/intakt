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
use Intakt\Core\Ai\Contract\TierNotMapped;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRoutingNotConfigured;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Domain\ModelRouting;
use Intakt\Core\Build\Domain\RoutingRules;
use Intakt\Core\Build\Infrastructure\ConfiguredBuildRouting;
use Intakt\Core\Dashboard\UseCase\ShowTeam\AccountState;
use Intakt\Core\Dashboard\UseCase\ShowTeam\AccountWindow;
use Intakt\Core\Dashboard\UseCase\ShowTeam\LedgerAccountSpend;
use Intakt\Core\Dashboard\UseCase\ShowTeam\PaidSpend;
use Intakt\Core\Dashboard\UseCase\ShowTeam\Team;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamAccount;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamRole;
use Intakt\Core\Dashboard\UseCase\ShowTeam\TeamRoster;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\ChangeDescription;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelNotConfigured;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\PathGlob;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;

#[CoversClass(TeamRoster::class)]
#[CoversClass(Team::class)]
#[CoversClass(TeamAccount::class)]
#[CoversClass(TeamRole::class)]
#[UsesClass(Account::class)]
#[UsesClass(TierChoice::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Paths::class)]
#[UsesClass(BuildFacts::class)]
#[UsesClass(ChangeDescription::class)]
#[UsesClass(Panel::class)]
#[UsesClass(PanelReviewer::class)]
#[UsesClass(ReviewerRole::class)]
#[UsesClass(ReviewerModel::class)]
#[UsesClass(ProjectNames::class)]
#[UsesClass(ConfiguredBuildRouting::class)]
#[UsesClass(ModelRouting::class)]
#[UsesClass(RoutingRules::class)]
#[UsesClass(PathGlob::class)]
#[UsesClass(BuildRoutingNotConfigured::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(AccountHandOff::class)]
#[UsesClass(AccountWindow::class)]
#[UsesClass(LedgerAccountSpend::class)]
#[UsesClass(PaidSpend::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(ConfiguredPrices::class)]
final class TeamRosterTest extends TestCase
{
    private const string NOW = '2026-11-25T12:00:00Z';

    public function testAnAccountIsListedOnceInTheOnePoolView(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'));

        self::assertSame(['claude_code.default'], $this->accountKeys($team));
    }

    public function testTheRosterCarriesTheLastPickOfEachProviderWithListedAccounts(): void
    {
        $picks = new PicksInMemory();
        $picks->record(new AccountPick(Provider::ClaudeCode, new Account(Provider::ClaudeCode, 'default'), [], new DateTimeImmutable('2026-11-28T11:00:00+00:00')));
        $picks->record(new AccountPick(Provider::ClaudeCode, null, [new LeftOutAccount(new Account(Provider::ClaudeCode, 'default'), LeftOutCause::AtWeeklyCeiling, null)], new DateTimeImmutable('2026-11-28T12:00:00+00:00')));

        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'), $picks);

        self::assertCount(1, $team->picks);
        self::assertNull($team->picks[0]->picked);
        self::assertEquals(new DateTimeImmutable('2026-11-28T12:00:00+00:00'), $team->picks[0]->at);
    }

    public function testAProviderWithoutListedAccountsShowsNoPick(): void
    {
        $picks = new PicksInMemory();
        $picks->record(new AccountPick(Provider::Codex, new Account(Provider::Codex, 'default'), [], new DateTimeImmutable('2026-11-28T12:00:00+00:00')));

        self::assertSame([], $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'), $picks)->picks);
    }

    public function testTheRosterCarriesTheLastHandOffOfEachProviderWithListedAccounts(): void
    {
        $picks = new PicksInMemory();
        $picks->recordHandOff(new AccountHandOff(new Account(Provider::ClaudeCode, 'default'), HandOffCause::Limit, new Account(Provider::ClaudeCode, 'team'), new DateTimeImmutable('2026-11-28T11:00:00+00:00')));
        $picks->recordHandOff(new AccountHandOff(new Account(Provider::ClaudeCode, 'team'), HandOffCause::TemporaryFailure, new Account(Provider::ClaudeCode, 'default'), new DateTimeImmutable('2026-11-28T12:00:00+00:00')));

        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default', 'team'), $picks);

        self::assertCount(1, $team->handOffs);
        self::assertSame('team', $team->handOffs[0]->left->name);
        self::assertSame(HandOffCause::TemporaryFailure, $team->handOffs[0]->cause);
    }

    public function testAProviderWithoutListedAccountsShowsNoHandOff(): void
    {
        $picks = new PicksInMemory();
        $picks->recordHandOff(new AccountHandOff(new Account(Provider::Codex, 'default'), HandOffCause::Limit, new Account(Provider::ClaudeCode, 'default'), new DateTimeImmutable('2026-11-28T12:00:00+00:00')));

        self::assertSame([], $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'), $picks)->handOffs);
    }

    public function testTheAccountStateStaysBesideThePick(): void
    {
        $picks = new PicksInMemory();
        $picks->record(new AccountPick(Provider::ClaudeCode, new Account(Provider::ClaudeCode, 'team'), [new LeftOutAccount(new Account(Provider::ClaudeCode, 'default'), LeftOutCause::CoolingDown, null)], new DateTimeImmutable('2026-11-28T12:00:00+00:00')));

        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default', 'team')->rejected('claude_code.default'), $picks);

        self::assertSame(AccountState::Rejected, $team->accounts[0]->state);
        self::assertSame(LeftOutCause::CoolingDown, $team->picks[0]->leftOut[0]->cause);
    }

    public function testEachListedAccountOfEachProviderIsListedInTheOwnersOrder(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'team', 'default')->accounts(Provider::OpenAi, 'default'));

        self::assertSame(['anthropic.team', 'anthropic.default', 'openai.default'], $this->accountKeys($team));
    }

    public function testAnInstallWithoutListedAccountsHasAnEmptyRoster(): void
    {
        self::assertSame([], $this->teamOf(new GivenInstall())->accounts);
    }

    public function testAListedAccountWithoutItsKeyIsShownAsHavingNoKey(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default', 'team')->withoutKey('anthropic.team'));

        self::assertSame([AccountState::Ready, AccountState::NoKey], array_map(static fn (TeamAccount $account): AccountState => $account->state, $team->accounts));
    }

    public function testAnExplicitDefaultAccountWithoutItsKeyIsShownAsHavingNoKey(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default')->withoutKey('anthropic.default'));

        self::assertSame(AccountState::NoKey, $team->accounts[0]->state);
    }

    public function testAnAccountWithoutItsKeyShowsNoKeyThoughItAlsoCoolsDown(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default')->withoutKey('anthropic.default')->coolingDown('anthropic.default')->rejected('anthropic.default'));

        self::assertSame(AccountState::NoKey, $team->accounts[0]->state);
    }

    public function testAFreeAccountIsReady(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default'));

        self::assertSame(AccountState::Ready, $team->accounts[0]->state);
    }

    public function testACoolingDownAccountShowsAsCoolingDown(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default')->coolingDown('anthropic.default'));

        self::assertSame(AccountState::CoolingDown, $team->accounts[0]->state);
    }

    public function testAnAccountWhoseKeyWasRejectedShowsAsRejectedThoughItAlsoCoolsDown(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default')->coolingDown('anthropic.default')->rejected('anthropic.default'));

        self::assertSame(AccountState::Rejected, $team->accounts[0]->state);
    }

    public function testTheAccountRowsExposeNoResetTimeAndNoCeilingValueAndOnlyThePicksCarryResets(): void
    {
        $fields = [...$this->publicFields(TeamAccount::class), ...$this->publicFields(Team::class)];

        self::assertSame(['account', 'state', 'roles', 'windows', 'spend', 'accounts', 'picks', 'handOffs'], $fields);
        self::assertSame(['window', 'usedPercent', 'ageInSeconds'], $this->publicFields(AccountWindow::class));
    }

    public function testAnAccountWithAMeasuredWindowCarriesItsUsedShareAndTheAgeOfTheReading(): void
    {
        $clock = new MockClock('2026-11-25T11:50:00Z');
        $readings = new ReadingsInMemory($clock);
        self::assertSame(ReadingOutcome::Recorded, $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'default'), UsageWindow::FiveHour, new Usage(46.4, new DateTimeImmutable('2026-11-25T14:00:00Z')))));
        $clock->modify('+10 minutes');

        $windows = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'), measured: $readings)->accounts[0]->windows;

        self::assertCount(1, $windows);
        self::assertSame([UsageWindow::FiveHour, 46, 600], [$windows[0]->window, $windows[0]->usedPercent, $windows[0]->ageInSeconds]);
    }

    public function testEveryMeasuredWindowOfAnAccountIsCarriedInTheOrderOfTheWindows(): void
    {
        $readings = new ReadingsInMemory(new MockClock(self::NOW));
        self::assertSame(ReadingOutcome::Recorded, $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'default'), UsageWindow::Weekly, new Usage(61.0, null))));
        self::assertSame(ReadingOutcome::Recorded, $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'default'), UsageWindow::FiveHour, new Usage(12.0, null))));

        $windows = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'), measured: $readings)->accounts[0]->windows;

        self::assertSame([UsageWindow::FiveHour, UsageWindow::Weekly], array_map(static fn (AccountWindow $window): UsageWindow => $window->window, $windows));
    }

    public function testAnAccountWithoutAMeasuredWindowCarriesNoWindow(): void
    {
        $readings = new ReadingsInMemory(new MockClock(self::NOW));
        self::assertSame(ReadingOutcome::Recorded, $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'home'), UsageWindow::Weekly, new Usage(61.0, null))));

        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default', 'home'), measured: $readings);

        self::assertSame([0, 1], [count($team->accounts[0]->windows), count($team->accounts[1]->windows)]);
    }

    public function testAnApiKeyAccountCarriesItsPaidSpendOfTodayAndThisWeek(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'overflow', 'idle'));

        self::assertSame(['0.4500 USD', '0.4500 USD'], [$team->accounts[0]->spend?->today->reading(), $team->accounts[0]->spend?->week->reading()]);
        self::assertSame('0.0000 USD', $team->accounts[1]->spend?->week->reading());
    }

    public function testASubscriptionAccountCarriesNoPaidSpend(): void
    {
        self::assertNull($this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default'))->accounts[0]->spend);
    }

    public function testTheDeveloperRoleListsTheProviderOfTheDefaultTier(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->project('alpha', Provider::ClaudeCode));

        self::assertSame(['Developer'], $this->roleNames($team->accounts[0]));
    }

    public function testASensitivePathRoutedToTheStrongTierOnAnotherVendorMakesThatVendorADeveloperToo(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->accounts(Provider::Anthropic, 'default')->project('alpha', Provider::ClaudeCode, Provider::Anthropic)->sensitivePaths('alpha', 'config/**'));

        self::assertSame(['Developer'], $this->roleNames($team->accounts[0]));
        self::assertSame(['Developer'], $this->roleNames($team->accounts[1]));
    }

    public function testAProviderATierLabelRoutesToIsADeveloper(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::OpenAi, 'default')->project('alpha', Provider::ClaudeCode)->tier('alpha', Tier::Light, Provider::OpenAi));

        self::assertSame(['Developer'], $this->roleNames($team->accounts[0]));
    }

    public function testAnUnmappedStrongTierKeepsTheDefaultTiersDeveloper(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Anthropic, 'default')->project('alpha', Provider::Anthropic)->unmapped('alpha', Tier::Strong));

        self::assertSame(['Developer'], $this->roleNames($team->accounts[0]));
    }

    public function testARoutedProviderTheBuildRuntimeCannotRunIsMarked(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->accounts(Provider::Anthropic, 'default')->project('alpha', Provider::ClaudeCode, Provider::Anthropic));

        self::assertSame('Developer (the build runtime cannot run it)', $team->accounts[0]->roles[0]->inWords());
        self::assertSame('Developer', $team->accounts[1]->roles[0]->inWords());
    }

    public function testARoutedCodexDeveloperIsOneTheBuildRuntimeRuns(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Codex, 'default')->project('alpha', Provider::Codex));

        self::assertSame('Developer', $team->accounts[0]->roles[0]->inWords());
    }

    public function testEveryReviewerOfThePanelIsAReviewerRoleOfItsProvider(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::OpenAi, 'default')->accounts(Provider::Anthropic, 'default')->project('alpha', Provider::ClaudeCode)->reviewer('alpha', 'correctness', Provider::OpenAi)->reviewer('alpha', 'style', Provider::Anthropic));

        self::assertSame(['Reviewer: correctness'], $this->roleNames($team->accounts[1]));
        self::assertSame(['Reviewer: style'], $this->roleNames($team->accounts[0]));
    }

    public function testAnAccountServesEachRoleOnceAlsoWhenTwoProjectsRouteToIt(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->project('alpha', Provider::ClaudeCode)->project('beta', Provider::ClaudeCode)->reviewer('alpha', 'style', Provider::ClaudeCode)->reviewer('beta', 'style', Provider::ClaudeCode));

        self::assertSame(['Developer', 'Reviewer: style'], $this->roleNames($team->accounts[0]));
    }

    public function testAnAccountWithoutItsKeyStillShowsItsRoles(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->withoutKey('claude_code.default')->project('alpha', Provider::ClaudeCode));

        self::assertSame(AccountState::NoKey, $team->accounts[0]->state);
        self::assertSame(['Developer'], $this->roleNames($team->accounts[0]));
    }

    public function testEveryAccountOfAProviderServesTheProvidersRoles(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default', 'team')->project('alpha', Provider::ClaudeCode));

        self::assertSame(['Developer'], $this->roleNames($team->accounts[1]));
    }

    public function testAProviderNoRoleUsesServesNone(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::Codex, 'default')->project('alpha', Provider::ClaudeCode));

        self::assertSame([], $team->accounts[0]->roles);
    }

    public function testAProjectWithoutRoutingOrPanelAddsNoRoleAndDoesNotStopTheRoster(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->project('alpha', Provider::ClaudeCode)->unrouted('alpha'));

        self::assertSame([], $team->accounts[0]->roles);
    }

    public function testAProjectWhoseTierCannotBeResolvedAddsNoRole(): void
    {
        $team = $this->teamOf(new GivenInstall()->accounts(Provider::ClaudeCode, 'default')->project('alpha', Provider::ClaudeCode)->unmapped('alpha', ...Tier::cases()));

        self::assertSame([], $team->accounts[0]->roles);
    }

    /**
     * @return list<string>
     */
    private function roleNames(TeamAccount $account): array
    {
        return array_map(static fn (TeamRole $role): string => $role->name, $account->roles);
    }

    private function teamOf(GivenInstall $install, PicksInMemory $picks = new PicksInMemory(), ?MeasuredUse $measured = null): Team
    {
        $clock = new MockClock(self::NOW);
        $listed = self::createStub(ListedAccounts::class);
        $listed->method('of')->willReturnCallback(static fn (Provider $provider): array => array_map(static fn (string $name): Account => new Account($provider, $name), $install->accounts[$provider->value] ?? []));
        $credentials = self::createStub(AccountCredentials::class);
        $credentials->method('areSet')->willReturnCallback(static fn (Account $account): bool => !in_array($account->key(), $install->withoutKey, true));
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('isCoolingDown')->willReturnCallback(static fn (Account $account): bool => in_array($account->key(), $install->coolingDown, true));
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => in_array($account->key(), $install->rejected, true));

        return new TeamRoster($listed, $credentials, $cooldowns, new ConfiguredBuildRouting($install->routing, new ModelRouting()), $this->tiers($install), $this->panels($install), $picks, $measured ?? new ReadingsInMemory($clock), UsageLedger::spendOf($this->paidRows(), $clock))->now();
    }

    private function tiers(GivenInstall $install): TierResolver
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames(...array_keys($install->tiers)));
        $tiers->method('configured')->willReturnCallback(static fn (string $project, Tier $tier): ResolvedModel => new ResolvedModel($install->tiers[$project][$tier->value] ?? throw new TierNotMapped($project, $tier), 'model'));

        return $tiers;
    }

    private function panels(GivenInstall $install): Panels
    {
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturnCallback(static function (string $project, ChangeDescription $change) use ($install): Panel {
            if (!$change->wantsFullReview() || !isset($install->reviewers[$project])) {
                throw new PanelNotConfigured($project);
            }

            return new Panel(array_map(static fn (string $role, Provider $provider): PanelReviewer => new PanelReviewer(new ReviewerRole($role, 'Prompt.'), new ReviewerModel(Tier::Standard, $provider), 1), array_keys($install->reviewers[$project]), $install->reviewers[$project]), QuorumPolicy::Majority);
        });

        return $panels;
    }

    // One priced call of the overflow key today, so a test can tell its spend from the nothing another key spent.
    private function paidRows(): UsageLedger
    {
        return new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'model' => 'big'])
            ->recordedAt('2026-11-25T10:01:00Z', ['call' => 'c1', 'phase' => 'settled', 'usages' => [['account' => 'anthropic.overflow', 'model' => 'big', 'prompt' => 100_000, 'completion' => 10_000, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => null, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null]]]);
    }

    /**
     * @return list<string>
     */
    private function accountKeys(Team $team): array
    {
        return array_map(static fn (TeamAccount $account): string => $account->account->key(), $team->accounts);
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function publicFields(string $class): array
    {
        return array_map(static fn (ReflectionProperty $property): string => $property->getName(), new ReflectionClass($class)->getProperties(ReflectionProperty::IS_PUBLIC));
    }
}
