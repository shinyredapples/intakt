<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class QuestionedHead
{
    public function __construct(
        public string $head,
    ) {
    }
}
