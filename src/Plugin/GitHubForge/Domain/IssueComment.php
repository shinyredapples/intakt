<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The edit is kept beside the author, because GitHub names only who posted a comment, so an edited text cannot be taken for its author's; null for a comment nobody edited.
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
