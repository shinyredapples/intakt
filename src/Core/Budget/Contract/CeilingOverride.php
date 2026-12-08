<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;

final readonly class CeilingOverride
{
    public function __construct(
        public Account $account,
        public UsageWindow $window,
        public float $percent,
        public DateTimeImmutable $until,
    ) {
    }
}
