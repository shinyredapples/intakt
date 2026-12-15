<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use Closure;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;

// Open until a test closes it or makes it unreadable, because the round start tests run no deploy.
final class DeployAdmission implements DeployReviewAdmission
{
    private bool $closed = false;

    private ?ReviewAdmissionUnknown $unknown = null;

    private ?Closure $onRelease = null;

    public function close(): void
    {
        $this->closed = true;
    }

    public function open(): void
    {
        $this->closed = false;
    }

    public function becomeUnreadable(ReviewAdmissionUnknown $unknown): void
    {
        $this->unknown = $unknown;
    }

    public function closedByADeploy(): bool
    {
        if ($this->unknown instanceof ReviewAdmissionUnknown) {
            throw $this->unknown;
        }

        return $this->closed;
    }

    public function startWhileOpen(Closure $start): mixed
    {
        if ($this->unknown instanceof ReviewAdmissionUnknown) {
            throw ReviewAdmissionClosed::unknown($this->unknown);
        }

        if ($this->closed) {
            throw ReviewAdmissionClosed::byADeploy();
        }

        try {
            return $start();
        } finally {
            if ($this->onRelease instanceof Closure) {
                ($this->onRelease)();
            }
        }
    }

    // Called where the real admission releases the round-start lock, so a test can see what has committed by then.
    public function onRelease(Closure $release): void
    {
        $this->onRelease = $release;
    }
}
