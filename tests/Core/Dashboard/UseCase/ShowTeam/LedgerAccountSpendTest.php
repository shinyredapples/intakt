<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowTeam;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Contract\UnpricedModels;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Dashboard\UseCase\ShowTeam\LedgerAccountSpend;
use Intakt\Core\Dashboard\UseCase\ShowTeam\PaidSpend;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(LedgerAccountSpend::class)]
#[CoversClass(PaidSpend::class)]
#[UsesClass(ConfiguredPrices::class)]
#[UsesClass(Cost::class)]
#[UsesClass(UnpricedModels::class)]
#[UsesClass(TokenFigures::class)]
#[UsesClass(TokenUsageRow::class)]
#[UsesClass(UsageStarted::class)]
#[UsesClass(UsageSettled::class)]
#[UsesClass(UsageUnsettled::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(Account::class)]
final class LedgerAccountSpendTest extends TestCase
{
    // A Wednesday, so the week began on Monday the 23rd.
    private const string NOW = '2026-11-25T12:00:00Z';

    public function testAnAccountsPricedRowsOfTodayAndOfThisWeekSumToItsDollarFigures(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'anthropic.overflow', 100_000, 10_000))
            ->recordedAt('2026-11-23T09:00:00Z', $this->started('c2'))
            ->recordedAt('2026-11-23T09:01:00Z', $this->settled('c2', 'anthropic.overflow', 100_000, 10_000));

        $spend = $this->spendOf($ledger)['anthropic.overflow'];

        self::assertSame(['0.4500 USD', '0.9000 USD'], [$spend->today->reading(), $spend->week->reading()]);
        self::assertSame('prices of 2026-11-01', $spend->week->priceDateReading());
    }

    public function testAUsageRowWithKnownInputAndNoOutputReadsAsUnknownSpend(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'anthropic.overflow', 100_000, 10_000))
            ->recordedAt('2026-11-25T11:00:00Z', $this->started('c2'))
            ->recordedAt('2026-11-25T11:01:00Z', $this->settled('c2', 'anthropic.overflow', 100_000, null));

        $spend = $this->spendOf($ledger)['anthropic.overflow'];

        self::assertSame(['unknown', 'unknown'], [$spend->today->reading(), $spend->week->reading()]);
    }

    public function testAUsageRowWithoutInputReadsAsUnknownSpend(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'anthropic.overflow', null, 10_000));

        self::assertSame('unknown', $this->spendOf($ledger)['anthropic.overflow']->week->reading());
    }

    public function testAnUnsettledCallStillCountsTheTokensItSpent(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', ['call' => 'c1', 'phase' => 'unsettled', 'failure' => 'RuntimeException', 'usages' => [$this->usage('anthropic.overflow', 100_000, 10_000)]]);

        self::assertSame('0.4500 USD', $this->spendOf($ledger)['anthropic.overflow']->today->reading());
    }

    public function testACallOfAModelWithoutAPriceReadsAsUnknownNamingTheModel(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1', 'unpriced'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'anthropic.overflow', 100, 10));

        self::assertSame('unknown, no price for unpriced', $this->spendOf($ledger)['anthropic.overflow']->today->reading());
    }

    public function testARowEarlierThisWeekCountsForTheWeekButNotForToday(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-24T23:59:00Z', $this->started('c1'))
            ->recordedAt('2026-11-24T23:59:59Z', $this->settled('c1', 'anthropic.overflow', 100_000, 10_000));

        $spend = $this->spendOf($ledger)['anthropic.overflow'];

        self::assertSame(['0.0000 USD', '0.4500 USD'], [$spend->today->reading(), $spend->week->reading()]);
    }

    public function testARowBeforeThisWeekLeavesTheWeekUnchanged(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-22T23:59:00Z', $this->started('c1'))
            ->recordedAt('2026-11-22T23:59:59Z', $this->settled('c1', 'anthropic.overflow', null, 10_000))
            ->recordedAt('2026-11-23T00:00:00Z', $this->started('c2'))
            ->recordedAt('2026-11-23T00:00:00Z', $this->settled('c2', 'anthropic.overflow', 100_000, 10_000));

        self::assertSame('0.4500 USD', $this->spendOf($ledger)['anthropic.overflow']->week->reading());
    }

    public function testRowsOfOneAccountNeverCountTowardAnother(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'anthropic.overflow', 100_000, 10_000))
            ->recordedAt('2026-11-25T11:00:00Z', $this->started('c2'))
            ->recordedAt('2026-11-25T11:01:00Z', $this->settled('c2', 'anthropic.backup', 100_000, null));

        $spends = $this->spendOf($ledger);

        self::assertSame(['0.4500 USD', 'unknown'], [$spends['anthropic.overflow']->week->reading(), $spends['anthropic.backup']->week->reading()]);
    }

    public function testASubscriptionsRowsAndRowsWithoutAnAccountAreNoPaidSpend(): void
    {
        $ledger = new UsageLedger()
            ->recordedAt('2026-11-25T10:00:00Z', $this->started('c1'))
            ->recordedAt('2026-11-25T10:01:00Z', $this->settled('c1', 'claude_code.default', 100_000, 10_000))
            ->recordedAt('2026-11-25T11:00:00Z', $this->started('c2'))
            ->recordedAt('2026-11-25T11:01:00Z', $this->settled('c2', null, 100_000, 10_000));

        self::assertSame([], $this->spendOf($ledger));
    }

    public function testAnAccountWithoutRowsHasNoSpendListed(): void
    {
        self::assertSame([], $this->spendOf(new UsageLedger()));
    }

    /**
     * @return array<string, PaidSpend>
     */
    private function spendOf(UsageLedger $ledger): array
    {
        return UsageLedger::spendOf($ledger, new MockClock(self::NOW))->byAccount();
    }

    /**
     * @return array<string, mixed>
     */
    private function started(string $call, string $model = 'big'): array
    {
        return ['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'model' => $model];
    }

    /**
     * @return array<string, mixed>
     */
    private function settled(string $call, ?string $account, ?int $prompt, ?int $completion): array
    {
        return ['call' => $call, 'phase' => 'settled', 'usages' => [$this->usage($account, $prompt, $completion)]];
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(?string $account, ?int $prompt, ?int $completion): array
    {
        return ['account' => $account, 'model' => 'big-20261101', 'prompt' => $prompt, 'completion' => $completion, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => null, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];
    }
}
