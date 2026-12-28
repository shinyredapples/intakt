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
        private bool $withdrawn = false,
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

    // Published all the same, because the forge shows a status on the head, but no review's judgement of it: Intakt took the round's verdicts back.
    public static function withdrawn(?HeadStatus $status): self
    {
        return new self(true, $status, withdrawn: true);
    }

    // An error is the review's own failure and no judgement of the head, so it is the one published status a retry may replace.
    public function allowsRetry(): bool
    {
        return !$this->published || HeadStatus::Error === $this->status;
    }

    // Wider than allowsRetry(), because a head that fails its boot after the ask has its round withdrawn with a published failure, and that answers no ask; only a verdict that still stands does.
    public function leavesAnAskedRetryOpen(): bool
    {
        return $this->withdrawn || $this->allowsRetry();
    }

    // Not by the status alone, because it stays pending from the withdrawal of a review until the forge took that withdrawal.
    public function stillWaitsForTheOwner(): bool
    {
        return HeadStatus::Pending === $this->status && !$this->withdrawn;
    }

    public function describe(): string
    {
        if (!$this->published) {
            return 'no published verdict';
        }

        return $this->status instanceof HeadStatus ? sprintf('a published verdict with status %s', $this->status->value) : 'a published verdict whose status was not kept';
    }
}
