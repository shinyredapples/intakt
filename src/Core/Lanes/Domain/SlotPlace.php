<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Where the task a build slot holds stands: none (free), claimed but not handed to its build yet (taken), or handed to its build (building).
enum SlotPlace: string
{
    case Free = 'free';
    case Taken = 'taken';
    case Building = 'building';
}
