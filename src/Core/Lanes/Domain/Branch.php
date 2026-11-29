<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A rework is built on the head branch of its pull request, so the head names the branch, also when two pull requests against different bases share it; a fresh build has no branch yet, so its issue names it. Each form has its own prefix, so no head an outside party chooses can spell another form, and a head too long for the column is kept by its digest under a third prefix.
final readonly class Branch
{
    private const int LONGEST_HEAD = 250;

    private function __construct(
        public string $project,
        public string $name,
    ) {
    }

    public static function of(string $project, int $issue, ?string $head): self
    {
        if (null === $head) {
            return new self($project, 'issue/'.$issue);
        }

        return new self($project, strlen($head) > self::LONGEST_HEAD ? 'head-sha256/'.hash('sha256', $head) : 'head/'.$head);
    }
}
