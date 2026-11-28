<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Taken apart from building, because a worker killed between its claim and its build leaves a task that was never started, and the next fill must start it first.
enum SlotPlace: string
{
    case Free = 'free';
    case Taken = 'taken';
    case Building = 'building';
}
