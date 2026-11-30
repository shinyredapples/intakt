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

    public function plusToday(Cost $cost): self
    {
        return new self($this->today->plus($cost), $this->week->plus($cost));
    }

    public function plusEarlierThisWeek(Cost $cost): self
    {
        return new self($this->today, $this->week->plus($cost));
    }
}
