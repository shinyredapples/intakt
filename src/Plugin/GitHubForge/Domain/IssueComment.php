<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The time of the last edit and not only that there was one, because an edited send-back counts from the edit; null for a comment nobody edited.
#[Exclude]
final readonly class IssueComment
{
    public function __construct(
        public string $author,
        public bool $byPerson,
        public ?string $editedAt,
        public bool $byThisApp,
        public string $body,
        public string $postedAt,
    ) {
    }
}
