<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BuildCheckout;
use Override;

// A local repository where the build names the project's GitHub address, because a test must not reach GitHub.
final readonly class LocalRemoteCheckout implements BuildCheckout
{
    public function __construct(
        private BuildCheckout $checkout,
        private string $repository,
    ) {
    }

    #[Override]
    public function updateMirror(string $project, string $remote): void
    {
        $this->checkout->updateMirror($project, LocalRemote::standingFor($remote, $this->repository));
    }

    #[Override]
    public function refreshMirror(string $project, string $remote): void
    {
        $this->checkout->refreshMirror($project, LocalRemote::standingFor($remote, $this->repository));
    }

    #[Override]
    public function makeClone(string $project, string|BranchHead $branch, string $directory): void
    {
        $this->checkout->makeClone($project, $branch, $directory);
    }

    #[Override]
    public function mirrorOf(string $project): string
    {
        return $this->checkout->mirrorOf($project);
    }

    #[Override]
    public function takeCheckedHead(string $project, BranchHead $head, string $directory): void
    {
        $this->checkout->takeCheckedHead($project, $head, $directory);
    }
}
