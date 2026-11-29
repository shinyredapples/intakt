<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

enum LaneTaskState: string
{
    case Waiting = 'waiting';
    case Building = 'building';
    case Parked = 'parked';
    case Pushed = 'pushed';
    case Failed = 'failed';
}
