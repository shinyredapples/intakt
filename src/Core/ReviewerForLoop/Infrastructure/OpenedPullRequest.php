<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A pull request a build of this install opened, by its canonical address.
#[Exclude]
final readonly class OpenedPullRequest
{
    public function __construct(
        public string $change,
        public int $task,
        public DateTimeImmutable $openedAt,
        public ?DateTimeImmutable $mergedAt = null,
    ) {
    }

    public function mergedOn(?DateTimeImmutable $moment): self
    {
        return clone($this, ['mergedAt' => $moment]);
    }
}
