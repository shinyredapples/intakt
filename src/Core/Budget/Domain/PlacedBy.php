<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

// Kept on each owner hold, because a deploy ends only the drain it placed and only the owner's undrain ends the owner's.
enum PlacedBy: string
{
    case Owner = 'owner';
    case Deploy = 'deploy';
}
