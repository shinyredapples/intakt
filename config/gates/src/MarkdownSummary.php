<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class MarkdownSummary
{
    public function __construct(
        public int $words,
        public bool $opensPage,
    ) {
    }

    public function fits(int $limit): bool
    {
        return $this->opensPage && $this->words > 0 && $this->words <= $limit;
    }
}
