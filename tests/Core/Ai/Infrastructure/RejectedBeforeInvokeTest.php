<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AccountFailoverPlatform::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(Account::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(EveryKeyRejected::class)]
final class RejectedBeforeInvokeTest extends TestCase
{
    public function testAKeyRejectionBetweenTierSelectionAndTheCallRecordsNoPick(): void
    {
        $cooldowns = self::createStub(AccountCooldowns::class);
        $clock = new MockClock();
        $cooldowns->method('freeAt')->willReturnOnConsecutiveCalls(null, $clock->now()->modify('+60 seconds'));
        $cooldowns->method('isRejected')->willReturn(true);
        $ranking = new RecordingRanking();
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => MockPlatformFactory::createPlatform('answer')], $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, new PicksInMemory());

        self::assertSame(0, $platform->secondsUntilFree('model'));
        $this->expectException(EveryKeyRejected::class);
        try {
            $platform->invoke('model', 'Review.');
        } finally {
            self::assertNull($ranking->recorded);
        }
    }
}
