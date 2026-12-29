<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Apart from Forge::fileAtHead(), because a caller that asks about main has a project and a commit but no pull request.
interface FilesAtCommit
{
    // Null when the commit holds no file at the path, because that is an answer and a failed read is none.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard]
    public function fileAt(string $project, CommitId $commit, string $path): ?FileContent;
}
