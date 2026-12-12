<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Closure;

interface RoundAdmission
{
    // The round is opened inside, so it is recorded before a drained deploy that waits to run its command counts the rounds again; refused with StartRefused while that command runs.
    /**
     * @template T
     *
     * @param Closure(): T $open
     *
     * @return T
     *
     * @throws StartRefused
     */
    public function whileAdmitted(Closure $open): mixed;
}
