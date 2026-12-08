<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

// A project at its limit is told apart from one whose count is unknown, because only a count read and recorded may be lifted by expiring room.
enum HeadsInFlightHold: string
{
    case Admits = 'admits';
    case AtTheLimit = 'at_the_limit';
    case Unknown = 'unknown';
}
