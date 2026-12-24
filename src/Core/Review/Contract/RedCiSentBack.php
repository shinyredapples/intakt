<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

// The review lane writes it and the cycle count and the rework read it, so its fields and its change matching live in one place.
#[Exclude]
final readonly class RedCiSentBack
{
    // $requestsBefore is the change's published requests for changes when the row was written, because a publication's time and the row's time can be equal, and only this count places the send-back between them.
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public int $failedJobs,
        public int $requestsBefore,
        // A failure by default, because rows written before #4792 carry no cause.
        public RedCiCause $cause = RedCiCause::CiFailed,
        // Null unless the forge's workflow scan cleared the head (docs/design/05-architecture/14-threat-model.md#ci-log-excerpts), and left out of the row then, so a count-only row keeps the shape rows had before #4788.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?RedactedCiExcerpt $excerpt = null,
        // Whether the head contained main when its CI ran, recorded then, because main moves on and a later answer would change old counts; true by default, because rows written before #5862 do not say and keep counting.
        public bool $containedMain = true,
    ) {
    }

    // Matched by the canonical change, like the rounds, so every head the change pushed counts in one row.
    public function isOf(string $change): bool
    {
        return ChangeAddress::sameChange($this->change, $change);
    }

    public function isOfHead(string $change, string $head): bool
    {
        return $this->head === $head && $this->isOf($change);
    }
}
