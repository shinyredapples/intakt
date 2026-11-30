<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobWatcher;

// The watcher of one running job with the output directory it reads, because the container's wait decides when to look and only the watcher what a look shows.
final readonly class ContainerLook
{
    public function __construct(
        private JobWatcher $watcher,
        private JobOutputDirectories $outputs,
        private string $directory,
    ) {
    }

    // An output the runner would refuse reaches the watcher as none, because the job writes it and the refusal at its end still applies, while a limit the watcher holds on its own figures must still be able to stop the job.
    /**
     * @param Closure(): bool $signal
     */
    public function lookWith(Closure $signal): void
    {
        try {
            $soFar = $this->outputs->read($this->directory);
        } catch (JobOutputRefused) {
            $soFar = null;
        }

        if ($this->watcher->shouldWindDown($soFar) && $signal()) {
            $this->watcher->signalled();
        }
    }

    public function dueBy(): ?DateTimeImmutable
    {
        return $this->watcher->lookAgainBy();
    }
}
