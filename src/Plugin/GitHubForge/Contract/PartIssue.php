<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The marker travels apart from the body, because it alone finds the part after a create whose answer was lost; the moment bounds that search to what was filed since the plan, and a retry may bring a later one, because the forge keeps when it first tried the part.
#[Exclude]
final readonly class PartIssue
{
    // How the marker of a follow-up task opens, because it is filed as a part is and yet is a task of its own, which sizing may split.
    public const string FOLLOW_UP_OPENS = '<!-- intakt:follow-up ';

    public function __construct(
        public string $title,
        public string $body,
        public string $marker,
        public IssueLabels $labels,
        public DateTimeImmutable $plannedAt,
    ) {
    }
}
