<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class WrittenComment
{
    public function __construct(
        public string $author,
        public string $body,
    ) {
    }
}
