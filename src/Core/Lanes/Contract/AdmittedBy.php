<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// Read by the lane after the caller's own CI read, so it can differ from what the caller decided.
enum AdmittedBy: string
{
    case FinishedCi = 'finished_ci';
    // CI pending for 30 minutes on the lane's read, so the caller must keep reading the head's CI after its round starts.
    case Age = 'age';
}
