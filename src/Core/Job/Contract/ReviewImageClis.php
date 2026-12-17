<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// The CLIs every review image gets from Intakt's own build steps, so a check at start can tell whether a review job finds the CLI its tier names (#5119).
interface ReviewImageClis
{
    /**
     * @throws ReviewImageClisUnknown
     */
    public function includes(string $cli): bool;
}
