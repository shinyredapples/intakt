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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(CoolingAccounts::class)]
#[UsesClass(ModelWaits::class)]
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
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);

        $platform->secondsUntilFree('model');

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
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);

        $platform->secondsUntilFree('model');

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
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, ['first' => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), $pinned, $ranking);

        $platform->secondsUntilFree('owner/model:router');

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
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, ['first' => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), $pinned, $ranking);

        self::assertSame(20, $platform->secondsUntilFree('owner/model:router'));
        self::assertSame(LeftOutCause::CoolingDown, $ranking->recorded?->leftOut[0]->cause);
        self::assertEquals(new DateTimeImmutable('2026-11-28T12:00:25+00:00'), $ranking->recorded->leftOut[0]->resetsAt);
    }
}
