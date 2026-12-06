<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

// Ranked in pick order: docs/design/05-architecture/03-choosing-work.md step 5.
enum OpenPullRequestWork: string
{
    case SentBackRework = 'sent-back-rework';
    case MergeOfMain = 'merge-of-main';
    case Other = 'other';

    public function rank(): int
    {
        return match ($this) {
            self::SentBackRework => 0,
            self::MergeOfMain => 1,
            self::Other => 2,
        };
    }
}
