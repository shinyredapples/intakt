<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The account that took the call keeps its own provider, because a build may continue on another vendor's account (T81).
#[Exclude]
final readonly class AccountHandOff
{
    public function __construct(
        public Account $left,
        public HandOffCause $cause,
        public Account $took,
        public DateTimeImmutable $at,
    ) {
    }
}
