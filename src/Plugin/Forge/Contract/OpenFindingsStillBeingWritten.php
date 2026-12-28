<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use RuntimeException;

// A wait and no failure, because the publication that holds the answer back ends by itself and the same question then has one.
final class OpenFindingsStillBeingWritten extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Whether Intakt wrote the open findings in the description is not known until its publication of this round has ended.');
    }
}
