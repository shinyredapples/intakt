<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Budget\Contract\SharedHold;
use RuntimeException;

// Thrown before a lookup, outside any claim transaction, so a hold found in the middle of a walk ends the walk where it stands: no further project is asked and nothing is claimed.
final class BuildsHeld extends RuntimeException
{
    public function __construct(
        public readonly SharedHold $hold,
    ) {
        parent::__construct(sprintf('New builds are held by a %s.', $hold->value));
    }
}
