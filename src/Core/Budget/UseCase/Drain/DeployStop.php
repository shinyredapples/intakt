<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Contracts\Service\ResetInterface;

// Set by the console's signal handler, so a deploy that is told to stop ends its command's processes and lifts its drain instead of exiting in the middle and skipping both.
final class DeployStop implements ResetInterface
{
    private ?int $signal = null;

    public function request(int $signal): void
    {
        $this->signal ??= $signal;
    }

    public function signal(): ?int
    {
        return $this->signal;
    }

    public function reset(): void
    {
        $this->signal = null;
    }
}
