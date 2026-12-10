<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

final readonly class FailedStepExcerpt
{
    /**
     * @param list<string> $lines
     */
    public function __construct(public string $step, public array $lines)
    {
    }
}
