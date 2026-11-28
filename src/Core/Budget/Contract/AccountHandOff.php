<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Both accounts belong to one provider, because a call never moves to another vendor's account.
#[Exclude]
final readonly class AccountHandOff
{
    public const string CAUSE_LIMIT = 'limit';

    public function __construct(
        public Provider $provider,
        public Account $left,
        public string $cause,
        public Account $takenBy,
        public DateTimeImmutable $at,
    ) {
    }
}
