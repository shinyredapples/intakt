<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowTeam;

use Intakt\Core\Budget\Contract\Cost;

final readonly class PaidSpend
{
    public function __construct(
        public Cost $today,
        public Cost $week,
    ) {
    }

    public static function none(): self
    {
        return new self(Cost::none(), Cost::none());
    }
}
