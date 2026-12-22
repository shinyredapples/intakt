<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use Intakt\Core\Platform\Contract\FigureKind;

// The page's text says what these two are for, so their days and totals come from the usage file and never go stale beside it.
final readonly class AccountDays
{
    private const string NAME = 'account-days';

    public function region(Usage $usage): PageRegion
    {
        $sentences = array_filter([
            $this->sentence('The '.UsageAccount::ClaudeApiKey->label().' spent %s tokens', $usage->of(account: UsageAccount::ClaudeApiKey)),
            $this->sentence(UsageVendor::Gpt->label().' spent %s tokens on '.UsageLane::Build->label(), $usage->of(UsageVendor::Gpt, UsageLane::Build)),
        ], static fn (string $sentence): bool => '' !== $sentence);

        if ([] === $sentences) {
            return new PageRegion(self::NAME, 'No measured tokens of the Claude API key or of GPT building are recorded yet.');
        }

        return new PageRegion(self::NAME, implode(' ', $sentences)."\n\n".new FigureSource(FigureKind::Measured, TokenCharts::USAGE)->line());
    }

    private function sentence(string $spent, Usage $usage): string
    {
        $days = [];

        foreach ($usage->rows as $row) {
            // Skipped, because a row can hold only reserved tokens, which are estimated and must not date the measured use.
            if ($row->tokens > 0) {
                $days[] = $row->day->format('Y-m-d');
            }
        }

        return [] === $days ? '' : sprintf($spent, new TokenReading()->measured($usage->total())).', first on '.min($days).' and last on '.max($days).'.';
    }
}
