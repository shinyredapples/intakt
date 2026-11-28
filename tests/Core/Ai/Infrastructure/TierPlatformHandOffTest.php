<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\LimitHandOffs;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// A tier with a substitute on another provider, so the test shows the hand-off stays on the call's own provider even when another vendor could answer, and the stand-in rule still decides the next start.
#[CoversClass(TierPlatform::class)]
#[CoversClass(AccountFailoverPlatform::class)]
#[UsesClass(LimitHandOffs::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(TierRequest::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
#[UsesClass(ResolvedModel::class)]
final class TierPlatformHandOffTest extends TestCase
{
    private NativeClock $clock;
    private PicksInMemory $picks;
    private FailingWhenRead $substitute;
    private TierPlatform $tier;

    public function testAReviewLimitedOnEveryAccountOfItsProviderNeverMovesToTheSubstitutesProviderMidCall(): void
    {
        $own = $this->tier->answering('project', Tier::Strong);
        $answer = $this->tier->invoke($own, TierRequest::of('review'));

        try {
            $answer->getResult();
            self::fail('Every account of the provider is limited, yet the answer was read.');
        } catch (Throwable $wait) {
            self::assertInstanceOf(EveryAccountCoolingDown::class, $wait);
            self::assertSame('Every account of provider "claude_code" is cooling down.', $wait->getMessage());
            self::assertEqualsWithDelta(3600, $wait->secondsUntilAnAccountIsFree, 2);
        }

        self::assertSame(Provider::ClaudeCode, $own->provider);
        self::assertSame(0, $this->substitute->calls);
        self::assertSame([], $this->picks->handOffs);
        self::assertSame([Provider::ClaudeCode], array_map(static fn (AccountPick $pick): Provider => $pick->provider, $this->picks->recorded));
    }

    public function testTheNextStartAfterEveryAccountWasLimitedGoesToTheSubstituteAsBefore(): void
    {
        try {
            $this->tier->invoke($this->tier->answering('project', Tier::Strong), TierRequest::of('review'))->getResult();
        } catch (EveryAccountCoolingDown) {
        }

        self::assertSame(Provider::Codex, $this->tier->answering('project', Tier::Strong)->provider);
    }

    protected function setUp(): void
    {
        $this->clock = new NativeClock();
        $this->picks = new PicksInMemory();
        $this->substitute = new FailingWhenRead(new RateLimitExceededException(3600));
        $readings = new ReadingsInMemory($this->clock);
        $cooldowns = new AccountCooldownWindows($readings, new ArrayAdapter(), new LockFactory(new InMemoryStore()), $this->clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::ClaudeCode->value => [Account::DEFAULT, 'team'], Provider::Codex->value => [Account::DEFAULT]]);
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);
        $own = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(3600)), 'team' => $this->limitedAsSent()], $cooldowns, $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
        $other = new AccountFailoverPlatform(Provider::Codex, [Account::DEFAULT => $this->substitute], $cooldowns, $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('hasSubstitutes')->willReturn(true);
        $resolver->method('configured')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'big'));
        $resolver->method('substitutes')->willReturn([new ResolvedModel(Provider::Codex, 'big')]);
        $platforms = new ServiceLocator([
            Provider::ClaudeCode->value => static fn (): AccountFailoverPlatform => $own,
            Provider::Codex->value => static fn (): AccountFailoverPlatform => $other,
        ]);
        $this->tier = new TierPlatform($resolver, $platforms, $cooldowns, new NullLogger());
    }

    private function limitedAsSent(): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException(new RateLimitExceededException(3600));

        return $platform;
    }
}
