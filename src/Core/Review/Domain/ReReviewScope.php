<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\ScopedReReview;

// The diff and the earlier review travel together, because a reviewer shown a delta must be told which head it starts from (docs/design/05-architecture/07-reviews.md).
final readonly class ReReviewScope
{
    private function __construct(
        public string $diff,
        public ?ScopedReReview $since,
        public ?ProtectedPart $protected = null,
    ) {
    }

    public static function whole(string $diff): self
    {
        return new self($diff, null);
    }

    // The whole diff when no delta could be made, when it is empty, because an approval must cite a line the diff it was shown changes, or when it is not shorter, because it would then save the reviewer nothing.
    public static function of(string $whole, ?string $delta, ScopedReReview $since): self
    {
        if (null === $delta || '' === trim($delta) || strlen($delta) >= strlen($whole)) {
            return self::whole($whole);
        }

        return new self($delta, $since);
    }

    public function withProtectedPart(ProtectedPart $protected): self
    {
        return clone ($this, ['protected' => $protected]);
    }
}
