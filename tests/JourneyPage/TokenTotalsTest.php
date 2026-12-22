<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenTotals::class)]
#[CoversClass(TokenReading::class)]
#[CoversClass(Usage::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(TokenCharts::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
#[UsesClass(UsageVendor::class)]
final class TokenTotalsTest extends TestCase
{
    public function testTheTotalsNameTheFirstAndTheLastUsageDayAndSplitByVendorAndLane(): void
    {
        $region = new TokenTotals()->region(new Usage([
            $this->row('2026-10-28', UsageAccount::GptSubscription, UsageLane::Review, 30_000_000),
            $this->row('2026-10-27', UsageAccount::Claude1, UsageLane::Build, 150_000_000),
            $this->row('2026-10-27', UsageAccount::Claude2, UsageLane::Review, 20_000_000),
        ]));

        self::assertSame('token-totals', $region->name);
        self::assertSame(<<<'MD'
            From 2026-10-27 to 2026-10-28 the loop spent 200M measured tokens on Intakt across every account: Claude 170M measured (building 150M measured, reviewing 20.00M measured) and GPT 30.00M measured (reviewing 30.00M measured). Building took 75% measured, reviewing 25% measured.

            Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.
            MD, $region->text);
    }

    public function testTokensAfterTheDeadlineAreAlsoShownApartFromThoseBeforeIt(): void
    {
        $text = new TokenTotals()->region(new Usage([
            $this->row('2026-11-21', UsageAccount::Claude1, UsageLane::Build, 5_000_000),
            $this->row('2026-11-22', UsageAccount::Claude1, UsageLane::Build, 7_000_000),
        ]))->text;

        self::assertStringContainsString('From 2026-11-21 to 2026-11-22 the loop spent 12.00M measured tokens', $text);
        self::assertStringContainsString("\n\nFrom 2026-11-21 to 2026-11-21, the last full day before the hackathon deadline, the loop spent 5.00M measured tokens", $text);
    }

    public function testUsageThatEndsOnTheLastFullDayBeforeTheDeadlineIsShownOnce(): void
    {
        $text = new TokenTotals()->region(new Usage([$this->row('2026-11-21', UsageAccount::Claude1, UsageLane::Build, 5_000_000)]))->text;

        self::assertStringNotContainsString('hackathon deadline', $text);
    }

    public function testUsageThatStartsAfterTheDeadlineIsShownOnce(): void
    {
        $text = new TokenTotals()->region(new Usage([$this->row('2026-11-22', UsageAccount::Claude1, UsageLane::Build, 5_000_000)]))->text;

        self::assertStringNotContainsString('hackathon deadline', $text);
    }

    public function testReservedTokensAreNamedAsEstimatedAndNeverAdded(): void
    {
        $text = new TokenTotals()->region(new Usage([$this->row('2026-10-27', UsageAccount::Claude1, UsageLane::Build, 5_000_000, 2_000_000)]))->text;

        self::assertStringContainsString('the loop spent 5.00M measured tokens', $text);
        self::assertStringContainsString('Beside them, 2.00M estimated tokens were reserved for steps that were killed before they reported usage; the totals and the charts leave them out.', $text);
        self::assertStringEndsWith('Estimated: '.TokenCharts::RESERVED.'.', $text);
    }

    public function testDaysWithoutTokensGiveATotalOfZeroWithoutShares(): void
    {
        $text = new TokenTotals()->region(new Usage([$this->row('2026-10-27', UsageAccount::Claude1, UsageLane::Build, 0)]))->text;

        self::assertStringStartsWith("From 2026-10-27 to 2026-10-27 the loop spent 0 measured tokens on Intakt across every account.\n", $text);
    }

    public function testAnEmptyUsageFileSaysThatNoTokenUseIsRecorded(): void
    {
        self::assertSame('No token use is recorded yet.', new TokenTotals()->region(new Usage([]))->text);
    }

    private function row(string $day, UsageAccount $account, UsageLane $lane, int $tokens, int $reserved = 0): TokenUsage
    {
        return new TokenUsage(new DateTimeImmutable($day.'T00:00:00Z'), UsageAccount::GptSubscription === $account ? UsageVendor::Gpt : UsageVendor::Claude, $account, $lane, $tokens, $reserved);
    }
}
