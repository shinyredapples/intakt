<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use Intakt\Core\Budget\Contract\DeployReviewAdmission;

// Open until a test closes it, because the watcher's tests run no deploy.
final class DeployAdmission implements DeployReviewAdmission
{
    private bool $closed = false;

    public function close(): void
    {
        $this->closed = true;
    }

    public function closedByADeploy(): bool
    {
        return $this->closed;
    }
}
