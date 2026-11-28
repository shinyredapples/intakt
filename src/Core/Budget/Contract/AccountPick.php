<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// No account picked when every account was left out, so the pick still says why none started and when each one resets.
#[Exclude]
final readonly class AccountPick
{
    /**
     * @param list<LeftOutAccount> $leftOut
     */
    public function __construct(
        public Provider $provider,
        public ?Account $picked,
        public array $leftOut,
        public DateTimeImmutable $at,
    ) {
    }
}
