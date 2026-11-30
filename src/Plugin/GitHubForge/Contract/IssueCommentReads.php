<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

interface IssueCommentReads
{
    // Every comment with its author or a failure, because a comment left unread would drop the waits it names.
    /**
     * @return list<WrittenComment>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function writtenOn(string $project, int $number): array;
}
