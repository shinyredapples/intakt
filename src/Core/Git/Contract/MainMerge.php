<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use NoDiscard;
use SensitiveParameter;

// Two steps, because the landing records the merged commit before the push, so the push it then sees on the pull request is known as its own (docs/design/05-architecture/08-merge.md, main is merged in last).
interface MainMerge
{
    /**
     * @throws BranchNotPushed
     */
    #[NoDiscard('a conflict pushes nothing and has to reach the landing')]
    public function prepare(BranchMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): PreparedMerge|MainConflicts;

    /**
     * @throws BranchNotPushed
     */
    public function publish(PreparedMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): void;
}
