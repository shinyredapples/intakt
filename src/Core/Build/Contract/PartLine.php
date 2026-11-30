<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints\Length;

// One part of a split as the model wrote it, a value and not a bare string because module contracts carry typed objects; excluded because structured output builds it, not the container.
#[Exclude]
final readonly class PartLine
{
    public function __construct(
        #[Length(min: 1, max: 1000)]
        #[Schema(description: 'One part as one line "<title> | done-when: <observable result> | verify: <command> | files: <paths> | depends on: <none, or part <n> naming earlier parts, separated by \', \'>".')]
        public string $line,
    ) {
    }
}
