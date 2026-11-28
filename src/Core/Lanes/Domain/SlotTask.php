<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

final readonly class SlotTask
{
    // The work source finds a task's pull request by a branch of the form <type>/<number>, so a fresh build's branch takes that form.
    private const string BRANCH_PREFIX = 'intakt/';

    public function __construct(
        public LaneProject $lane,
        public int $number,
    ) {
    }

    public function branch(): string
    {
        return self::BRANCH_PREFIX.$this->number;
    }
}
