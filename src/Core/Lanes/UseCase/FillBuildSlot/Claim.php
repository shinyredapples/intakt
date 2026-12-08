<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

enum Claim: string
{
    case Taken = 'taken';
    case TakenOnExpiringRoom = 'taken_on_expiring_room';
    case Held = 'held';
    case Lost = 'lost';
    case Outranked = 'outranked';
    case CapFull = 'cap_full';
    case CapOpened = 'cap_opened';
    case CapClosed = 'cap_closed';
    case OnHold = 'on_hold';
}
