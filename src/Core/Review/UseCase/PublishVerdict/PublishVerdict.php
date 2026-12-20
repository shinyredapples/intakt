<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\CommandMessage;

final readonly class PublishVerdict implements CommandMessage
{
    // Null for the publication queued with the judging, the number of the retry for one the recovery queued, which is dropped once its head is superseded or its verdict published.
    public function __construct(
        public string $roundId,
        public ?int $retry = null,
    ) {
    }
}
