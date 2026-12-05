<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

// One finding of the weekly flow review as the model wrote it; property names are the JSON field names because structured output ignores serializer name mapping, and excluded because that output builds it, not the container.
#[Exclude]
final readonly class FlowFinding
{
    // At least one character that is no Unicode space, separator, control or format character, because a finding of only such characters (a no-break space included, which trim() keeps) names no measured cause, change or check.
    private const string VISIBLE = '/[^\s\p{Z}\p{Cc}\p{Cf}]/u';

    public function __construct(
        #[NotBlank]
        #[Regex(pattern: self::VISIBLE)]
        #[Length(min: 1, max: 2000)]
        #[Schema(description: 'The measured cause: the figure of the report that shows it.')]
        public string $cause,
        #[NotBlank]
        #[Regex(pattern: self::VISIBLE)]
        #[Length(min: 1, max: 2000)]
        #[Schema(description: 'The one change to the loop\'s flow you propose.')]
        public string $change,
        #[NotBlank]
        #[Regex(pattern: self::VISIBLE)]
        #[Length(min: 1, max: 2000)]
        #[Schema(description: 'How its effect is checked: the figure that should move and when to look again.')]
        public string $check,
    ) {
    }
}
