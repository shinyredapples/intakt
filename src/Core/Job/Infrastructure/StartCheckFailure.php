<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\StartCheck;

final readonly class StartCheckFailure
{
    public function __construct(
        public StartCheck $check,
        public string $reason,
    ) {
    }
}
