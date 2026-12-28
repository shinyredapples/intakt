<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunCatchUp;

use ArrayObject;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpAttempt;
use Intakt\Core\Review\UseCase\RunCatchUp\ReviewerRoom;
use Intakt\Tests\Core\Ai\Infrastructure\AccountWindowsOnAClock;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Over the real tier selection and two accounts, because the room is right only when the call it admits finds the same model and account free.
#[CoversClass(ReviewerRoom::class)]
#[CoversClass(TierPlatform::class)]
#[UsesClass(AccountChoice::class)]
#[UsesClass(AccountFailoverPlatform::class)]
#[UsesClass(CatchUpAttempt::class)]
#[UsesClass(CatchUpDue::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(PinnedProviderCooldownWindows::class)]
final class ReviewerRoomTest extends TestCase
{
    private const string OWN = 'acme/reviewer:first';

    private const string FALLBACK = 'acme/reviewer:second';

    private const string FAILED_ON = 'openai_compatible.default';

    private MockClock $clock;

    private PinnedProviderCooldownWindows $pins;

    public function testARetryIsAnsweredByThePinnedFallbackOnTheOtherAccountWhileTheOwnModelIsFreeOnlyOnTheRefusedOne(): void
    {
        $this->pins->coolDown($this->pin('team', 'first'), 60);
        $tiers = $this->tiers();
        $choice = new AccountChoice(self::FAILED_ON);

        $room = $this->room($tiers)->freeModelFor($this->attemptBeside(self::FAILED_ON));
        $answering = $tiers->answering('alpha', Tier::Standard, $choice->except);
        $answer = $tiers->invoke($answering, TierRequest::of('Review.')->withDefaults(...$choice->asOption()))->asText();

        self::assertSame([self::OWN, 'team answered as '.self::FALLBACK, 'openai_compatible.team'], [$room?->model, $answer, $choice->used]);
        self::assertSame(self::OWN, $tiers->answering('alpha', Tier::Standard)->model);
    }

    public function testARetryHasNoRoomWhileBothPinsCoolOnTheOtherAccountThoughAFirstRunHas(): void
    {
        $this->pins->coolDown($this->pin('team', 'first'), 60);
        $this->pins->coolDown($this->pin('team', 'second'), 60);
        $room = $this->room($this->tiers());

        self::assertNull($room->freeModelFor($this->attemptBeside(self::FAILED_ON)));
        self::assertSame(self::OWN, $room->freeModelFor($this->attemptBeside(null))?->model);
    }

    #[TestWith(['anthropic.default', null])]
    #[TestWith(['openai.default', null])]
    #[TestWith([self::FAILED_ON, self::OWN])]
    #[TestWith(['openai_compatible.gone', self::OWN])]
    public function testARetryHasRoomOnlyOnTheVendorOfTheAccountThatFailed(string $failedOn, ?string $model): void
    {
        self::assertSame($model, $this->room($this->tiers())->freeModelFor($this->attemptBeside($failedOn))?->model);
    }

    #[TestWith(['codex.default'])]
    #[TestWith([null])]
    public function testACatchUpWaitsWhileNoCodexAccountHasALoginAndRunsOnceOneIsCopiedIn(?string $failedOn): void
    {
        $logins = new ArrayObject();
        $room = $this->roomOverCodexLogins($logins);
        $rooms = [];

        foreach ([[], ['team'], []] as $kept) {
            $logins->exchangeArray($kept);
            $rooms[] = $room->freeModelFor($this->attemptBeside($failedOn))?->model;
        }

        self::assertSame([null, 'big', null], $rooms);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-10-28T12:00:00+00:00');
        $this->pins = new PinnedProviderCooldownWindows(new ArrayAdapter(), $this->clock, new LockFactory(new InMemoryStore()), new NullLogger());
    }

    private function pin(string $account, string $routerProvider): PinnedProvider
    {
        return new PinnedProvider(new Account(Provider::OpenAiCompatible, $account), $routerProvider);
    }

    private function tiers(): TierPlatform
    {
        $cooldowns = new AccountWindowsOnAClock($this->clock, [Provider::OpenAiCompatible->value => [Account::DEFAULT, 'team']]);
        $accounts = new AccountFailoverPlatform(Provider::OpenAiCompatible, [Account::DEFAULT => $this->account(Account::DEFAULT), 'team' => $this->account('team')], $cooldowns, $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory());

        return new TierPlatform($this->resolver(), new ServiceLocator([Provider::OpenAiCompatible->value => static fn (): PlatformInterface => $accounts]), $cooldowns, new NullLogger(), $this->clock);
    }

    private function account(string $name): PlatformInterface
    {
        return MockPlatformFactory::createPlatform(static fn (Model $model): string => $name.' answered as '.$model->getName());
    }

    private function resolver(): ConfiguredTierResolver
    {
        return new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'openai_compatible', 'model' => self::OWN, 'substitutes' => [['provider' => 'openai_compatible', 'model' => self::FALLBACK]]]]]], []);
    }

    private function room(TierPlatform $tiers): ReviewerRoom
    {
        return new ReviewerRoom($this->resolver(), $tiers);
    }

    // Both accounts are listed all the time, because a login is a file the owner can remove and copy in while Intakt runs.
    /**
     * @param ArrayObject<int, string> $kept
     */
    private function roomOverCodexLogins(ArrayObject $kept): ReviewerRoom
    {
        $logins = self::createStub(CodexLoginState::class);
        $logins->method('hasLogin')->willReturnCallback(static fn (string $account): bool => in_array($account, $kept->getArrayCopy(), true));
        $cooldowns = new AccountWindowsOnAClock($this->clock, [Provider::Codex->value => [Account::DEFAULT, 'team']]);
        $accounts = new AccountFailoverPlatform(Provider::Codex, [Account::DEFAULT => $this->account(Account::DEFAULT), 'team' => $this->account('team')], $cooldowns, $this->clock, new NullLogger(), $this->pins, new OwnersOrderRanking(), new PicksInMemory(), $logins);
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'codex', 'model' => 'big']]]], []);

        return new ReviewerRoom($resolver, new TierPlatform($resolver, new ServiceLocator([Provider::Codex->value => static fn (): PlatformInterface => $accounts]), $cooldowns, new NullLogger(), $this->clock));
    }

    private function attemptBeside(?string $except): CatchUpAttempt
    {
        return new CatchUpAttempt(new CatchUpDue('round', 'reviewer', 'role', Tier::Standard, 'alpha', 'change', 'head', 'main', 'landed', new DateTimeImmutable('2026-10-28T10:00:00+00:00'), false), $except);
    }
}
