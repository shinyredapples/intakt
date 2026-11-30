<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use RuntimeException;

// Thrown inside the claim's transaction, so the transaction rolls the claim back; the handler then chooses again with the new standing.
final class ProjectMustStillBeFurthestBehindItsShare extends RuntimeException
{
    public function __construct(string $project)
    {
        parent::__construct(sprintf('Another slot started a build while this one chose, so %s is no longer furthest behind its weekly share.', $project));
    }
}
