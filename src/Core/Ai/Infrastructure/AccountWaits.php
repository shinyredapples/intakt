<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of every account's wait together with the time its last hold ends, because a hold ends that many seconds after its own lookup and the whole-second wait alone cannot say when that was.
#[Exclude]
final readonly class AccountWaits
{
    /**
     * @param array<string, int>               $waits
     * @param array<string, DateTimeImmutable> $ends
     */
    public function __construct(
        public array $waits,
        public array $ends,
    ) {
    }
}
