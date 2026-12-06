<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

enum Claim: string
{
    case Taken = 'taken';
    case Lost = 'lost';
    case Outranked = 'outranked';
    case Held = 'held';
    case Capped = 'capped';
}
