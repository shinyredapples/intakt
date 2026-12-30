<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteCredential;
use NoDiscard;
use Override;
use SensitiveParameter;

// The real merge of main runs against a local repository where the landing names the project's GitHub address, because a test must not reach GitHub; without the credential, because a repository on disk takes none.
final readonly class LocalRemoteMainMerge implements MainMerge
{
    public function __construct(
        private MainMerge $merges,
        private string $repository,
    ) {
    }

    #[Override]
    #[NoDiscard('a conflict pushes nothing and has to reach the landing')]
    public function prepare(BranchMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): PreparedMerge|MainConflicts
    {
        return $this->merges->prepare($merge, LocalRemote::standingFor($remote, $this->repository));
    }

    #[Override]
    public function publish(PreparedMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): void
    {
        $this->merges->publish($merge, LocalRemote::standingFor($remote, $this->repository));
    }
}
