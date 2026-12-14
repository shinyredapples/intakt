<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

enum AdmittedBy: string
{
    case FinishedCi = 'finished_ci';
    // Kept apart from FinishedCi, because the lane read the head's CI pending, so a caller keeps reading it after the round starts.
    case Age = 'age';
}
