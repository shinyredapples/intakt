<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use RuntimeException;

// Thrown inside the claim's transaction, so the claim is rolled back and the slot orders the projects again; it says nothing about the task, which is therefore not passed over.
final class AdmissionOrderOutdated extends RuntimeException
{
    public static function byAnotherStart(): self
    {
        return new self('Another slot started a build since this slot ordered the projects by their weekly shares.');
    }
}
