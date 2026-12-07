<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure\ReviewerAnswer;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;

// Property names are the JSON field names, as in Finding; excluded because the serializer builds it, not the container.
#[Exclude]
final readonly class CitedLine
{
    public function __construct(
        #[NotBlank]
        public string $file,
        // Not Positive, for the reason Finding's line gives: upstream/ai-platform-positive-boolean-exclusive-minimum
        #[GreaterThanOrEqual(1)]
        public int $line,
        // Required, because a number without its side would be matched against both files' numbering.
        public DiffSide $side,
    ) {
    }
}
