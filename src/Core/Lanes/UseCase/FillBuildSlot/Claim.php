<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

enum Claim: string
{
    case Taken = 'taken';
    case TakenOnExpiringRoom = 'taken_on_expiring_room';
    case Lost = 'lost';
    case Outranked = 'outranked';
    case CapFull = 'cap_full';
    case AtTheLimit = 'at_the_limit';

    public function isTaken(): bool
    {
        return self::Taken === $this || self::TakenOnExpiringRoom === $this;
    }
}
