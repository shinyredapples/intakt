<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use RuntimeException;

final class AdmissionBusy extends RuntimeException
{
    public static function byAnotherSlot(): self
    {
        return new self('Another slot is claiming a task; this slot orders the projects again once that claim is done.');
    }
}
