<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\NotBlank;

// Property names are the JSON field names because Symfony AI's structured output ignores serializer name mapping; excluded because that output builds it, not the container.
#[Exclude]
final readonly class DecidedFinding
{
    public function __construct(
        #[NotBlank]
        public string $id,
        #[Schema(description: 'A P1 or P2 finding stays on the act list whatever its mark, unless it is marked as about an unchanged line; mark it defer or reject only when you disagree, and give your reason as note. A P3 finding that is a local edit in a file the change touches, needing no new design, is act; defer is for a P3 finding that needs its own design or tests or files outside the change. A finding marked as about an unchanged line, of any severity, is act only when the change makes that line wrong; it is defer when it is an old defect the change does not affect, and also when you are unsure whether the change makes the line wrong.')]
        public Mark $mark,
        #[Schema(description: 'The id of another finding you were given with the same cause in the same file (one change reported twice), or null.')]
        public ?string $same_cause_as = null,
        #[Schema(description: 'Your reason in one sentence when you mark a P1 or P2 finding defer or reject, or null.')]
        public ?string $note = null,
    ) {
    }
}
