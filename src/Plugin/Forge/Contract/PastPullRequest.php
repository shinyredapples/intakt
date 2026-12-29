<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PastPullRequest
{
    public function __construct(
        public ChangeId $id,
        // Null when the forge names no author, because a deleted account leaves its pull requests behind.
        public ?string $author,
        public IssueNumbers $closes,
        public DateTimeImmutable $openedAt,
        public ?DateTimeImmutable $closedAt = null,
        public ?DateTimeImmutable $mergedAt = null,
    ) {
    }
}
