<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Override;

// The guard's default, so a caller built on the configured ceilings alone needs no store.
final readonly class NoCeilingOverrides implements CeilingOverrides
{
    #[Override]
    public function activeFor(Account $account, DateTimeImmutable $at): ActiveCeilingOverrides
    {
        return new ActiveCeilingOverrides([]);
    }
}
