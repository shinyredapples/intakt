<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ProviderOutage;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Tests\Core\Budget\PicksInMemory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

// Two listed Codex accounts, `default` and `team`, both with a platform, because a listed account gets one with or without its login.
#[CoversClass(TierPlatform::class)]
#[CoversClass(AccountFailoverPlatform::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountChoice::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(EveryKeyRejected::class)]
#[UsesClass(EveryProviderOut::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(Provider::class)]
#[UsesClass(ProviderOutage::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Tier::class)]
#[UsesClass(TierRequest::class)]
final class TierPlatformCodexLoginTest extends TestCase
{
    private MockClock $clock;

    private AccountWindowsOnAClock $cooldowns;

    /** @var list<string> */
    private array $withALogin = [];

    private int $readsUntilEveryLoginIsGone = 0;

    public function testAFreeSubstituteAnswersWhenTheOnlyAccountWithALoginCoolsDown(): void
    {
        $this->withALogin = ['default'];
        $this->cooldowns->coolDown($this->codex('default'), 60);

        self::assertSame(Provider::OpenAi, $this->tierPlatform()->answering('substituted', Tier::Strong)->provider);
    }

    public function testAFreeSubstituteAnswersWhenNoAccountHasALogin(): void
    {
        self::assertSame(Provider::OpenAi, $this->tierPlatform()->answering('substituted', Tier::Strong)->provider);
    }

    public function testTheTierStaysOnItsOwnModelWhileAnAccountWithALoginIsFree(): void
    {
        $this->withALogin = ['team'];
        $this->cooldowns->coolDown($this->codex('default'), 60);

        self::assertSame(Provider::Codex, $this->tierPlatform()->answering('substituted', Tier::Strong)->provider);
    }

    public function testALoginCopiedInBetweenTwoSelectionsCountsAtTheNextOne(): void
    {
        $tiers = $this->tierPlatform();
        $before = $tiers->answering('substituted', Tier::Strong)->provider;

        $this->withALogin = ['team'];

        self::assertSame([Provider::OpenAi, Provider::Codex], [$before, $tiers->answering('substituted', Tier::Strong)->provider]);
    }

    public function testATierWhoseSubstituteIsOutTooNamesTheWaitOfTheAccountWithALogin(): void
    {
        $this->withALogin = ['default'];
        $this->cooldowns->coolDown($this->codex('default'), 60);
        $this->cooldowns->coolDown(new Account(Provider::OpenAi, Account::DEFAULT), 30);

        self::assertSame('Every provider of the tier is out: codex for 60 s, openai for 30 s.', $this->outageOf('substituted'));
    }

    public function testATierWhoseSubstituteIsOutTooNamesAProviderWithoutALoginAsDisabled(): void
    {
        $this->cooldowns->coolDown(new Account(Provider::OpenAi, Account::DEFAULT), 30);

        self::assertSame('Every provider of the tier is out: codex disabled, openai for 30 s.', $this->outageOf('substituted'));
    }

    public function testATierWithoutSubstitutesWaitsForItsOnlyAccountWithALogin(): void
    {
        $this->withALogin = ['default'];
        $this->cooldowns->coolDown($this->codex('default'), 60);

        try {
            $this->tierPlatform()->answering('alone', Tier::Strong);
            self::fail('A model was chosen though its only account with a login cools down.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertSame(60, $out->secondsUntilAnAccountIsFree);
        }
    }

    // Never a wait, because the account would be called, rejected and waited for again without an end.
    public function testATierWithoutSubstitutesWhoseOnlyLoginWasRejectedIsTheRejection(): void
    {
        $this->withALogin = ['default'];
        $this->cooldowns->coolDownRejected($this->codex('default'));

        $this->expectException(EveryKeyRejected::class);

        $this->tierPlatform()->answering('alone', Tier::Strong);
    }

    public function testATierWithoutSubstitutesKeepsItsOwnModelWhenNoAccountHasALogin(): void
    {
        self::assertSame(Provider::Codex, $this->tierPlatform()->answering('alone', Tier::Strong)->provider);
    }

    public function testACallThatMustAvoidAnAccountIsRefusedAsAWaitWhenNoAccountHasALogin(): void
    {
        $this->expectExceptionObject(EveryAccountCoolingDown::besideTheRefusedOne(Provider::Codex));

        $this->tierPlatform()->answering('alone', Tier::Strong, 'codex.default');
    }

    public function testACallThatMustAvoidAnAccountIsNotSentWhenTheLastLoginDisappearsAfterTheSelection(): void
    {
        $this->withALogin = ['team'];
        $tiers = $this->tierPlatform();
        $choice = new AccountChoice('codex.default');
        $model = $tiers->answering('alone', Tier::Strong, $choice->except);
        $this->withALogin = [];

        try {
            $answer = $tiers->invoke($model, TierRequest::of('review')->withDefaults(...$choice->asOption()))->asText();
            self::fail('A call was sent though no account has a login: '.$answer);
        } catch (EveryAccountCoolingDown) {
            self::assertNull($choice->used);
        }
    }

    public function testACallSkipsTheAccountWithoutALogin(): void
    {
        $this->withALogin = ['team'];
        $tiers = $this->tierPlatform();

        $answer = $tiers->invoke($tiers->answering('alone', Tier::Strong), TierRequest::of('review'));

        self::assertSame('team answered', $answer->asText());
    }

    // Up to three, because a selection that read again for each question (usable, rejected, free, limited) would meet the change before any of the later ones.
    /**
     * @return iterable<string, array{int}>
     */
    public static function readsBeforeTheLoginIsGone(): iterable
    {
        yield 'after the first read' => [1];
        yield 'after the second read' => [2];
        yield 'after the third read' => [3];
    }

    #[DataProvider('readsBeforeTheLoginIsGone')]
    public function testAFreeSubstituteAnswersWhenTheOnlyLoginDisappearsDuringTheSelection(int $reads): void
    {
        $this->withALogin = ['default'];
        $this->readsUntilEveryLoginIsGone = $reads;
        $this->cooldowns->coolDown($this->codex('default'), 60);

        self::assertSame(Provider::OpenAi, $this->tierPlatform()->answering('substituted', Tier::Strong)->provider);
    }

    #[DataProvider('readsBeforeTheLoginIsGone')]
    public function testATierWhoseSubstituteIsOutTooKeepsTheLimitOfALoginThatDisappearsDuringTheSelection(int $reads): void
    {
        $this->withALogin = ['default'];
        $this->readsUntilEveryLoginIsGone = $reads;
        $this->cooldowns->coolDownLimited($this->codex('default'), 60);
        $this->cooldowns->coolDown(new Account(Provider::OpenAi, Account::DEFAULT), 30);

        try {
            $this->tierPlatform()->answering('substituted', Tier::Strong);
            self::fail('A model was chosen though every provider of its tier is out.');
        } catch (EveryProviderOut $out) {
            self::assertSame([[60, true], [30, false]], array_map(static fn (ProviderOutage $outage): array => [$outage->secondsUntilFree, $outage->isRateLimited], $out->outages));
        }
    }

    #[DataProvider('readsBeforeTheLoginIsGone')]
    public function testATierWithoutSubstitutesWaitsOutTheLimitOfALoginThatDisappearsDuringTheSelection(int $reads): void
    {
        $this->withALogin = ['default'];
        $this->readsUntilEveryLoginIsGone = $reads;
        $this->cooldowns->coolDownLimited($this->codex('default'), 60);

        try {
            $this->tierPlatform()->answering('alone', Tier::Strong);
            self::fail('A model was chosen though its only account with a login cools down.');
        } catch (EveryAccountCoolingDown $out) {
            self::assertSame([60, true], [$out->secondsUntilAnAccountIsFree, $out->isRateLimited]);
        }
    }

    public function testALookAheadCountsTheSameLoginsAsASelection(): void
    {
        $tiers = $this->tierPlatform();
        $without = $this->providersThatCouldAnswer($tiers, 'substituted');
        $this->withALogin = ['team'];

        self::assertSame([['openai'], ['codex']], [$without, $this->providersThatCouldAnswer($tiers, 'substituted')]);
    }

    public function testALookAheadWhileEveryProviderIsOutGivesOnlyThoseAWaitBringsBack(): void
    {
        $this->cooldowns->coolDown(new Account(Provider::OpenAi, Account::DEFAULT), 30);
        $tiers = $this->tierPlatform();
        $withoutALogin = $this->providersThatCouldAnswer($tiers, 'substituted');

        $this->withALogin = ['default'];
        $this->cooldowns->coolDown($this->codex('default'), 60);

        self::assertSame([['openai'], ['codex', 'openai']], [$withoutALogin, $this->providersThatCouldAnswer($tiers, 'substituted')]);
    }

    public function testALookAheadOnATierWithoutSubstitutesGivesItsOwnModelAlsoWhileItIsOut(): void
    {
        $this->withALogin = ['default'];
        $this->cooldowns->coolDown($this->codex('default'), 60);

        self::assertSame(['codex'], $this->providersThatCouldAnswer($this->tierPlatform(), 'alone'));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02 12:00:00', 'UTC');
        $this->cooldowns = new AccountWindowsOnAClock($this->clock, ['codex' => ['default', 'team'], 'openai' => [Account::DEFAULT]]);
    }

    /**
     * @return list<string>
     */
    private function providersThatCouldAnswer(TierPlatform $tiers, string $project): array
    {
        return array_map(static fn (ResolvedModel $model): string => $model->provider->value, $tiers->couldAnswer($project, Tier::Strong));
    }

    private function codex(string $name): Account
    {
        return new Account(Provider::Codex, $name);
    }

    private function outageOf(string $project): string
    {
        try {
            $this->tierPlatform()->answering($project, Tier::Strong);
        } catch (EveryProviderOut $out) {
            return $out->getMessage();
        }

        throw new LogicException('A tier whose every provider is out was answered.');
    }

    private function tierPlatform(): TierPlatform
    {
        $own = ['provider' => 'codex', 'model' => 'big'];
        $resolver = new ConfiguredTierResolver([
            'alone' => ['tiers' => ['strong' => $own]],
            'substituted' => ['tiers' => ['strong' => [...$own, 'substitutes' => [['provider' => 'openai', 'model' => 'other']]]]],
        ], []);
        $logins = self::createStub(CodexLoginState::class);
        $logins->method('hasLogin')->willReturnCallback($this->hasLogin(...));
        $platforms = new ServiceLocator([
            Provider::Codex->value => fn (): AccountFailoverPlatform => $this->accountsOf(Provider::Codex, ['default', 'team'], $logins),
            Provider::OpenAi->value => fn (): AccountFailoverPlatform => $this->accountsOf(Provider::OpenAi, [Account::DEFAULT], null),
        ]);

        return new TierPlatform($resolver, $platforms, $this->cooldowns, new NullLogger(), $this->clock);
    }

    // Counted at `team`, because a read of the logins asks for every listed account and `team` is the last.
    private function hasLogin(string $account): bool
    {
        $hasLogin = in_array($account, $this->withALogin, true);
        if ('team' === $account && 0 === --$this->readsUntilEveryLoginIsGone) {
            $this->withALogin = [];
        }

        return $hasLogin;
    }

    /**
     * @param non-empty-list<string> $names
     */
    private function accountsOf(Provider $provider, array $names, ?CodexLoginState $logins): AccountFailoverPlatform
    {
        $platforms = [];
        foreach ($names as $name) {
            $platforms[$name] = MockPlatformFactory::createPlatform($name.' answered');
        }

        return new AccountFailoverPlatform($provider, $platforms, $this->cooldowns, $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory(), $logins);
    }
}
