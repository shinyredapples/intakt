<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The newest publication of one head's rounds; a publication without a kept status (before migration Version20261212110000, or written again by the release before) is published all the same, so it never reads as unpublished.
#[Exclude]
final readonly class HeadVerdict
{
    private function __construct(
        public bool $published,
        public ?HeadStatus $status,
    ) {
    }

    public static function unpublished(): self
    {
        return new self(false, null);
    }

    public static function published(?HeadStatus $status): self
    {
        return new self(true, $status);
    }

    // An error is the review's own failure and no judgement of the head, so it is the one published status a retry may replace.
    public function allowsRetry(): bool
    {
        return !$this->published || HeadStatus::Error === $this->status;
    }

    public function describe(): string
    {
        if (!$this->published) {
            return 'no published verdict';
        }

        return $this->status instanceof HeadStatus ? sprintf('a published verdict with status %s', $this->status->value) : 'a published verdict whose status was not kept';
    }
}
