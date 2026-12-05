<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Platform\Contract\CommandMessage;

// One message per project, so a provider failure retries only that project's review.
final readonly class ReviewFlow implements CommandMessage
{
    public function __construct(public string $project)
    {
    }
}
