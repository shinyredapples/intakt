<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// A tag can be moved by a rebuild, so a caller that must run, and remember the result of, one exact image asks for the id the tag names now.
interface JobImages
{
    /**
     * @throws DockerEngineFailed
     */
    public function idOf(string $image): string;
}
