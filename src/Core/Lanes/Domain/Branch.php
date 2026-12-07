<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A rework is built on the head branch of its pull request, so the head names the branch, also when two pull requests against different bases share it; a fresh build has no branch yet, so its issue names it. Each form has its own prefix, so no head an outside party chooses can spell another form. A head is kept by its lowercase hex digest, never as written: the unique index inherits the engine's collation, and a case- or accent-insensitive one (the MySQL and MariaDB default) would otherwise hold `fix/API` and `fix/api` as one branch; the digest also fits the column whatever the head's length.
final readonly class Branch
{
    public const string OF_A_FRESH_BUILD = 'issue/';

    private function __construct(
        public string $project,
        public string $name,
    ) {
    }

    public static function of(string $project, int $issue, ?string $head): self
    {
        if (null === $head) {
            return new self($project, self::OF_A_FRESH_BUILD.$issue);
        }

        return new self($project, 'head-sha256/'.hash('sha256', $head));
    }
}
