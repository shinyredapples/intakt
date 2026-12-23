<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Contract\RefusedPush;
use Intakt\Plugin\Forge\Contract\ChangeId;
use NoDiscard;
use Override;

// The real push goes to a local repository where the build names the project's GitHub address, because a test must not reach GitHub.
final readonly class LocalRemotePush implements BranchPush
{
    public function __construct(
        private BranchPush $branches,
        private string $repository,
    ) {
    }

    #[Override]
    #[NoDiscard('a merge-main outcome has to go back to the builder, and a refused push to its caller')]
    public function push(BranchPushRequest $request): PushedBranch|MainConflicts|RefusedPush
    {
        return $this->branches->push($this->local($request));
    }

    #[Override]
    public function openChange(BranchPushRequest $request, PushedBranch $pushed): ChangeId
    {
        return $this->branches->openChange($this->local($request), $pushed);
    }

    private function local(BranchPushRequest $request): BranchPushRequest
    {
        return new BranchPushRequest(
            $request->project,
            $request->repository,
            LocalRemote::standingFor($request->remote, $this->repository),
            $request->branch,
            $request->accepted,
            $request->text,
            $request->mustContain,
        );
    }
}
