<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The owner's few places as the build lane sees them, because a build known to need the owner would only bring one more request to a full queue: docs/design/05-architecture/08-merge.md
interface OwnerCapOnBuilds
{
    // Null when the build may start. Otherwise the commit whose record says that the task needs the owner, so the caller tells the owner once about each. Asked about fresh builds alone, because a rework of an open pull request is never held back. It reserves nothing.
    public function commitThatDefers(string $project, int $issue): ?string;
}
