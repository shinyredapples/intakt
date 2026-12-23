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

    public function period(): string
    {
        $days = array_map(static fn (TokenUsage $row): string => $row->day->format('Y-m-d'), $this->rows);

        return [] === $days ? 'no day' : min($days).' to '.max($days);
    }
}
