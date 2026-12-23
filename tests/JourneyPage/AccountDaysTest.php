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
#[UsesClass(UsageAccount::class)]
#[UsesClass(UsageLane::class)]
#[UsesClass(UsageVendor::class)]
final class AccountDaysTest extends TestCase
{
    public function testTheApiKeyAndGptBuildingAreNamedWithTheirTotalsAndTheirFirstAndLastDays(): void
    {
        $region = new AccountDays()->region(new Usage([
            $this->apiKey(new DateTimeImmutable('2026-11-19T00:00:00Z'), 65_000_000),
            $this->apiKey(new DateTimeImmutable('2026-11-06T00:00:00Z'), 53_000_000),
            $this->gpt(new DateTimeImmutable('2026-12-07T00:00:00Z'), UsageLane::Build, 1_500_000),
            $this->gpt(new DateTimeImmutable('2026-12-12T00:00:00Z'), UsageLane::Build, 2_500_000),
        ]));

        self::assertSame('account-days', $region->name);
        self::assertSame(<<<'MD'
            The Claude API key spent 118M measured tokens, first on 2026-11-06 and last on 2026-11-19. GPT spent 4.00M measured tokens on building, first on 2026-12-07 and last on 2026-12-12.

            Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.
            MD, $region->text);
    }

    public function testADayWithoutMeasuredTokensMovesNeitherTheFirstNorTheLastDay(): void
    {
        $text = $this->text(
            $this->apiKey(new DateTimeImmutable('2026-11-05T00:00:00Z'), 0),
            $this->apiKey(new DateTimeImmutable('2026-11-06T00:00:00Z'), 7_000_000),
            $this->apiKey(new DateTimeImmutable('2026-11-07T00:00:00Z'), 0, 9_000_000),
        );

        self::assertStringStartsWith('The Claude API key spent 7.00M measured tokens, first on 2026-11-06 and last on 2026-11-06.', $text);
    }

    public function testClaudeSubscriptionsAndGptReviewsAreInNeitherSentence(): void
    {
        $text = $this->text(
            new TokenUsage(new DateTimeImmutable('2026-10-27T00:00:00Z'), UsageVendor::Claude, UsageAccount::Claude1, UsageLane::Build, 5_000_000, 0),
            $this->gpt(new DateTimeImmutable('2026-11-04T00:00:00Z'), UsageLane::Review, 6_000_000),
            $this->gpt(new DateTimeImmutable('2026-12-07T00:00:00Z'), UsageLane::Build, 2_000_000),
        );

        self::assertStringStartsWith("GPT spent 2.00M measured tokens on building, first on 2026-12-07 and last on 2026-12-07.\n", $text);
    }

    public function testWithoutApiKeyUseOrGptBuildingNoFigureIsClaimed(): void
    {
        $text = $this->text($this->gpt(new DateTimeImmutable('2026-11-04T00:00:00Z'), UsageLane::Review, 6_000_000));

        self::assertSame('No measured tokens of the Claude API key or of GPT building are recorded yet.', $text);
    }

    public function testReservedTokensAloneAreNotCalledNoUse(): void
    {
        $text = $this->text(
            $this->apiKey(new DateTimeImmutable('2026-11-07T00:00:00Z'), 0, 9_000_000),
            new TokenUsage(new DateTimeImmutable('2026-12-07T00:00:00Z'), UsageVendor::Gpt, UsageAccount::GptSubscription, UsageLane::Build, 0, 4_000_000),
        );

        self::assertSame('No measured tokens of the Claude API key or of GPT building are recorded yet.', $text);
    }

    private function apiKey(DateTimeImmutable $day, int $tokens, int $reserved = 0): TokenUsage
    {
        return new TokenUsage($day, UsageVendor::Claude, UsageAccount::ClaudeApiKey, UsageLane::Build, $tokens, $reserved);
    }

    private function gpt(DateTimeImmutable $day, UsageLane $lane, int $tokens): TokenUsage
    {
        return new TokenUsage($day, UsageVendor::Gpt, UsageAccount::GptSubscription, $lane, $tokens, 0);
    }

    private function text(TokenUsage ...$rows): string
    {
        return new AccountDays()->region(new Usage(array_values($rows)))->text;
    }
}
