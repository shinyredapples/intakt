<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure\Fixtures;

use Override;
use Symfony\Component\Process\Process;

// A process that waits for a file, written once an exit check after waitUntil() found it running, because no other order shows a check that does not wait for the exit.
final class HeldProcess extends Process
{
    private string $file = '';

    private bool $outputRead = false;

    public function releasedBy(string $file): self
    {
        $this->file = $file;

        return $this;
    }

    #[Override]
    public function waitUntil(callable $callback): bool
    {
        $met = parent::waitUntil($callback);
        $this->outputRead = true;

        return $met;
    }

    #[Override]
    public function isRunning(): bool
    {
        $running = parent::isRunning();
        $this->releaseOnceChecked($running);

        return $running;
    }

    #[Override]
    public function getExitCode(): ?int
    {
        $code = parent::getExitCode();
        $this->releaseOnceChecked(null === $code);

        return $code;
    }

    private function releaseOnceChecked(bool $running): void
    {
        if ($this->outputRead && $running) {
            touch($this->file);
        }
    }
}
