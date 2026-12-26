<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The edit is kept beside the author, because GitHub's listing names only who posted a comment, so an edited text cannot be taken for its author's. Null when the listed times are equal, which hides an edit in the second of the posting; GitHubCommentEdits asks for that one by the node id.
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
        public ?string $nodeId = null,
    ) {
    }
}
