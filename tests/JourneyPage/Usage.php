<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;

final readonly class Usage
{
    /**
     * @param list<TokenUsage> $rows
     */
    public function __construct(public array $rows)
    {
    }

    public function total(): int
    {
        return array_sum(array_map(static fn (TokenUsage $row): int => $row->tokens, $this->rows));
    }

    public function reserved(): int
    {
        return array_sum(array_map(static fn (TokenUsage $row): int => $row->reserved, $this->rows));
    }

    public function until(DateTimeImmutable $lastDay): self
    {
        return new self(array_values(array_filter($this->rows, static fn (TokenUsage $row): bool => $row->day <= $lastDay)));
    }

    public function of(?UsageVendor $vendor = null, ?UsageLane $lane = null, ?UsageAccount $account = null): self
    {
        return new self(array_values(array_filter($this->rows, static fn (TokenUsage $row): bool => in_array($vendor, [null, $row->vendor], true) && in_array($lane, [null, $row->lane], true) && in_array($account, [null, $row->account], true))));
    }

    public function period(): string
    {
        $days = array_map(static fn (TokenUsage $row): string => $row->day->format('Y-m-d'), $this->rows);

        return [] === $days ? 'no day' : min($days).' to '.max($days);
    }
}
