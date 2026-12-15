<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;

// Open until a test closes it or makes it unreadable, because the watcher's tests run no deploy.
final class DeployAdmission implements DeployReviewAdmission
{
    private bool $closed = false;

    private ?ReviewAdmissionUnknown $unknown = null;

    public function close(): void
    {
        $this->closed = true;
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
}
