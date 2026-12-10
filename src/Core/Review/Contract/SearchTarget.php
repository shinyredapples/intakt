<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\NotBlank;

// What a reviewer looked for when it claims something is missing, kept apart from the finding's own file and symbol, which cite where the claim applies; excluded because the answer builds it, not the container.
#[Exclude]
final readonly class SearchTarget
{
    public function __construct(
        #[Schema(description: 'What was searched for: "name" for a class, method or constant, "file" for a path, "test" for a test.')]
        public SearchTargetKind $kind,
        #[NotBlank]
        #[Schema(description: 'The exact name, path or test name that was searched for, as written in the code.')]
        public string $value,
    ) {
    }
}
