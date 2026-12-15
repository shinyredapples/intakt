<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A pull request head an open question of a rework run holds up, named by its commit.
#[Exclude]
final readonly class QuestionedHead
{
    public function __construct(
        public string $head,
    ) {
    }
}
