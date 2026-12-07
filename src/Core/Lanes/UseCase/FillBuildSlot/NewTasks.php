<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

// Three answers, not a held flag, because a start on expiring room must be checked again under the admission lock, where two slots could otherwise spend the same room.
enum NewTasks: string
{
    case Start = 'start';
    case Wait = 'wait';
    case StartOnExpiringRoom = 'start_on_expiring_room';
}
