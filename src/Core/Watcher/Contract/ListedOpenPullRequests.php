<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Review\Contract\ChangeAddress;

// Compared in canonical spelling, because the forge lists a pull request as it spells the repository while a round may name it in another spelling.
final readonly class ListedOpenPullRequests
{
    /** @var array<string, true> */
    private array $canonical;

    public function __construct(string ...$addresses)
    {
        $this->canonical = array_fill_keys(array_map(ChangeAddress::canonical(...), array_values($addresses)), true);
    }

    public function holds(string $change): bool
    {
        return isset($this->canonical[ChangeAddress::canonical($change)]);
    }
}
