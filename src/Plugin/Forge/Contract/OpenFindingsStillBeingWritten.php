<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use RuntimeException;

// A wait and no failure, because the publication that holds the answer back ends by itself and the same question then has one.
final class OpenFindingsStillBeingWritten extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Intakt is still publishing this round, so whether it wrote the open findings in the description is not known yet.');
    }
}
