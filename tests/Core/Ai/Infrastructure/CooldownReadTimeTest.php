<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\PinnedProviderCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(CoolingAccounts::class)]
#[CoversClass(ModelWaits::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(Account::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
final class CooldownReadTimeTest extends TestCase
{
    public function testACeilingEndingAfterTheObservedCooldownKeepsItsCauseWhenTheRankingIsSlow(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $ceiling = $clock->now()->modify('+61 seconds');
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn(60);
        $ranking = new SlowCeilingRanking($clock, 2, $ceiling);
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, new PicksInMemory());

        $platform->secondsUntilStart('model');

        self::assertSame(LeftOutCause::AtWeeklyCeiling, $ranking->recorded?->leftOut[0]->cause);
        self::assertEquals($ceiling, $ranking->recorded->leftOut[0]->resetsAt);
    }

    public function testACeilingEndingAfterAnEarlierAccountsCooldownKeepsItsCauseWhenALaterLookupIsSlow(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $ceiling = $clock->now()->modify('+62 seconds');
        $reads = 0;
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback(static function () use ($clock, &$reads): int {
            if (2 === ++$reads) {
                $clock->sleep(5);
            }

            return 60;
        });
        $ranking = new SlowCeilingRanking($clock, 0, $ceiling);
        $platforms = ['first' => MockPlatformFactory::createPlatform('answer'), 'second' => MockPlatformFactory::createPlatform('answer')];
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, new PicksInMemory());

        $platform->secondsUntilStart('model');

        self::assertSame(LeftOutCause::AtWeeklyCeiling, $ranking->recorded?->leftOut[0]->cause);
    }

    public function testASlowPinnedProviderLookupDoesNotMoveTheAccountsOwnCooldownPastALaterCeiling(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $ceiling = $clock->now()->modify('+62 seconds');
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn(60);
        $pinned = self::createStub(PinnedProviderCooldowns::class);
        $pinned->method('secondsUntilFree')->willReturnCallback(static function () use ($clock): int {
            $clock->sleep(5);

            return 20;
        });
        $ranking = new SlowCeilingRanking($clock, 0, $ceiling);
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, ['first' => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), $pinned, $ranking, new PicksInMemory());

        $platform->secondsUntilStart('owner/model:router');

        self::assertSame(LeftOutCause::AtWeeklyCeiling, $ranking->recorded?->leftOut[0]->cause);
        self::assertEquals($ceiling, $ranking->recorded->leftOut[0]->resetsAt);
    }

    public function testASlowPinnedProviderLookupStillWaitsTheLongerHoldInWholeSeconds(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn(10);
        $pinned = self::createStub(PinnedProviderCooldowns::class);
        $pinned->method('secondsUntilFree')->willReturnCallback(static function () use ($clock): int {
            $clock->sleep(5);

            return 20;
        });
        $ranking = new SlowCeilingRanking($clock, 0, $clock->now()->modify('+1 second'));
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, ['first' => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), $pinned, $ranking, new PicksInMemory());

        self::assertSame(20, $platform->secondsUntilStart('owner/model:router'));
        self::assertSame(LeftOutCause::CoolingDown, $ranking->recorded?->leftOut[0]->cause);
        self::assertEquals(new DateTimeImmutable('2026-11-28T12:00:25+00:00'), $ranking->recorded->leftOut[0]->resetsAt);
    }

    public function testAFreePinReadLateDoesNotReplaceTheAccountsOwnCooldownEnd(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $ownEnd = $clock->now()->modify('+2 seconds');
        $waits = new ModelWaits(Provider::ClaudeCode, ['first'], $this->coolingFor(2), $this->pinReadSlowly($clock, 5, 0), $clock);

        $read = $waits->withEnds('router');

        self::assertSame(2, $read->waits['first']);
        self::assertEquals($ownEnd, $read->ends['first']);
    }

    public function testAFreePinReadLateDoesNotHideACeilingThatOutlastsTheCooldown(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $ceiling = $clock->now()->modify('+3 seconds');
        $ranking = new SlowCeilingRanking($clock, 0, $ceiling);
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, ['first' => MockPlatformFactory::createPlatform('answer')], $this->coolingFor(2), $clock, new NullLogger(), $this->pinReadSlowly($clock, 5, 0), $ranking, new PicksInMemory());

        $platform->secondsUntilStart('owner/model:router');

        self::assertSame(LeftOutCause::AtWeeklyCeiling, $ranking->recorded?->leftOut[0]->cause);
        self::assertEquals($ceiling, $ranking->recorded->leftOut[0]->resetsAt);
    }

    public function testAFreeAccountUnderACoolingPinEndsWhenThePinDoes(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $waits = new ModelWaits(Provider::ClaudeCode, ['first'], $this->coolingFor(0), $this->pinReadSlowly($clock, 5, 20), $clock);

        $read = $waits->withEnds('router');

        self::assertSame(20, $read->waits['first']);
        self::assertEquals(new DateTimeImmutable('2026-11-28T12:00:25+00:00'), $read->ends['first']);
    }

    private function coolingFor(int $seconds): AccountCooldowns
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturn($seconds);

        return $cooldowns;
    }

    private function pinReadSlowly(MockClock $clock, int $lookupSeconds, int $wait): PinnedProviderCooldowns
    {
        $pins = self::createStub(PinnedProviderCooldowns::class);
        $pins->method('secondsUntilFree')->willReturnCallback(static function () use ($clock, $lookupSeconds, $wait): int {
            $clock->sleep($lookupSeconds);

            return $wait;
        });

        return $pins;
    }
}
