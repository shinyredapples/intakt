<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;

// The guard takes the caller's instant and no clock here, so the override lookup and every reset and pace check of one decision see the same second.
interface CeilingOverrides
{
    public function activeFor(Account $account, DateTimeImmutable $at): ActiveCeilingOverrides;
}
