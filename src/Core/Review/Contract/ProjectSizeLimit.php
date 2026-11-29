<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The project is a field, not an array key, because PHP turns a key of digits such as 2024 into an integer.
final readonly class ProjectSizeLimit
{
    public function __construct(public string $project, public ReviewSizeLimit $limit)
    {
    }
}
