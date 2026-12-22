<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;

// The sentences name the first and the last day of the usage file itself, so their dates and their totals cannot disagree.
final readonly class TokenTotals
{
    private const string NAME = 'token-totals';

    private TokenReading $reading;

    public function __construct()
    {
        $this->reading = new TokenReading();
    }

    public function region(Usage $usage): PageRegion
    {
        if ([] === $usage->rows) {
            return new PageRegion(self::NAME, 'No token use is recorded yet.');
        }

        // The deadline was at 18:00 CET on 2026-11-22, so the day before is the last one that counts in full.
        $lastFullDay = new DateTimeImmutable('2026-11-21T00:00:00Z');
        $beforeTheDeadline = $usage->until($lastFullDay);
        $reserved = $usage->reserved();
        $sources = [
            new FigureSource(FigureKind::Measured, TokenCharts::USAGE),
            ...($reserved > 0 ? [new FigureSource(FigureKind::Estimated, TokenCharts::RESERVED)] : []),
        ];

        return new PageRegion(self::NAME, implode("\n\n", [
            $this->sentences('From '.$usage->period(), $usage),
            ...(in_array(count($beforeTheDeadline->rows), [0, count($usage->rows)], true) ? [] : [$this->sentences('Up to '.$lastFullDay->format('Y-m-d').', the last full day before the hackathon deadline, with usage recorded from '.$beforeTheDeadline->period().',', $beforeTheDeadline)]),
            ...($reserved > 0 ? ['Beside them, '.$this->reading->estimated($reserved).' tokens were reserved for steps that were killed before they reported usage; the totals and the charts leave them out.'] : []),
            implode(' ', array_map(static fn (FigureSource $source): string => $source->line(), $sources)),
        ]));
    }

    private function sentences(string $opening, Usage $usage): string
    {
        $total = $usage->total();
        $spent = $opening.' the loop spent '.$this->reading->measured($total).' tokens on Intakt across every account';

        if (0 === $total) {
            return $spent.'.';
        }

        $vendors = array_filter(UsageVendor::cases(), static fn (UsageVendor $vendor): bool => $usage->of($vendor)->total() > 0);

        return $spent.': '.implode(' and ', array_map(fn (UsageVendor $vendor): string => $this->vendor($vendor, $usage), $vendors)).'. '.$this->shares($usage->of(lane: UsageLane::Build)->total(), $total);
    }

    private function vendor(UsageVendor $vendor, Usage $usage): string
    {
        $lanes = array_filter(UsageLane::cases(), static fn (UsageLane $lane): bool => $usage->of($vendor, $lane)->total() > 0);

        return $vendor->label().' '.$this->reading->measured($usage->of($vendor)->total()).' ('.implode(', ', array_map(fn (UsageLane $lane): string => $lane->label().' '.$this->reading->measured($usage->of($vendor, $lane)->total()), $lanes)).')';
    }

    // The second share is what the first leaves, so the two rounded shares always add up to the whole.
    private function shares(int $building, int $total): string
    {
        $percent = (int) round(100 * $building / $total);
        $marked = static fn (int $share): string => new Figures()->marked($share.'%', FigureKind::Measured);

        return ucfirst(UsageLane::Build->label()).' took '.$marked($percent).', '.UsageLane::Review->label().' '.$marked(100 - $percent).'.';
    }
}
