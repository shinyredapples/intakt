<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// By its canonical address, because rows can spell the address of one pull request differently.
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

    // Its own merge proves the opening too, because the forge's clock can put a quick merge before the row that recorded it.
    public function wasOpenedBy(DateTimeImmutable $moment): bool
    {
        return min($this->openedAt, $this->mergedAt ?? $this->openedAt) <= $moment;
    }
}
