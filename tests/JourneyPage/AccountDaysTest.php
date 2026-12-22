<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountDays::class)]
#[CoversClass(Usage::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(TokenCharts::class)]
#[UsesClass(TokenReading::class)]
#[UsesClass(TokenUsage::class)]
final class AccountDaysTest extends TestCase
{
    public function testTheApiKeyAndGptBuildingAreNamedWithTheirTotalsAndTheirFirstAndLastDays(): void
    {
        $region = new AccountDays()->region(new Usage([
            $this->apiKey('2026-11-19', 65_000_000),
            $this->apiKey('2026-11-06', 53_000_000),
            $this->gpt('2026-12-07', UsageLane::Build, 1_500_000),
            $this->gpt('2026-12-12', UsageLane::Build, 2_500_000),
        ]));

        self::assertSame('account-days', $region->name);
        self::assertSame(<<<'MD'
            The Claude API key spent 118M measured tokens, first on 2026-11-06 and last on 2026-11-19. GPT spent 4.00M measured tokens on building, first on 2026-12-07 and last on 2026-12-12.

            Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.
            MD, $region->text);
    }

    public function testADayWithoutMeasuredTokensMovesNeitherTheFirstNorTheLastDay(): void
    {
        $text = $this->text($this->apiKey('2026-11-05', 0), $this->apiKey('2026-11-06', 7_000_000), $this->apiKey('2026-11-07', 0, 9_000_000));

        self::assertStringStartsWith('The Claude API key spent 7.00M measured tokens, first on 2026-11-06 and last on 2026-11-06.', $text);
    }

    public function testClaudeSubscriptionsAndGptReviewsAreInNeitherSentence(): void
    {
        $text = $this->text(
            new TokenUsage(new DateTimeImmutable('2026-10-27'), UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, 5_000_000, 0),
            $this->gpt('2026-11-04', UsageLane::Review, 6_000_000),
            $this->gpt('2026-12-07', UsageLane::Build, 2_000_000),
        );

        self::assertStringStartsWith("GPT spent 2.00M measured tokens on building, first on 2026-12-07 and last on 2026-12-07.\n", $text);
    }

    public function testWithoutApiKeyUseOrGptBuildingNoFigureIsClaimed(): void
    {
        self::assertSame('No use of the Claude API key and no building by GPT is recorded yet.', $this->text($this->gpt('2026-11-04', UsageLane::Review, 6_000_000)));
    }

    private function apiKey(string $day, int $tokens, int $reserved = 0): TokenUsage
    {
        return new TokenUsage(new DateTimeImmutable($day), UsageVendor::Claude, UsageAccount::ClaudeApiKey, UsageLane::Build, $tokens, $reserved);
    }

    private function gpt(string $day, UsageLane $lane, int $tokens): TokenUsage
    {
        return new TokenUsage(new DateTimeImmutable($day), UsageVendor::Gpt, UsageAccount::GptSubscription, $lane, $tokens, 0);
    }

    private function text(TokenUsage ...$rows): string
    {
        return new AccountDays()->region(new Usage(array_values($rows)))->text;
    }
}
