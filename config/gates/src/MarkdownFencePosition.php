<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class MarkdownFencePosition
{
    /**
     * @param list<int> $lists
     */
    public function __construct(
        public array $lists,
        public ?string $fence,
        public MarkdownLineKind $kind,
        public bool $inComment = false,
        public bool $opensItem = false,
        public bool $reopened = false,
    ) {
    }
}
