<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\CommandMessage;
use ReflectionProperty;

final readonly class PublishVerdict implements CommandMessage
{
    // Null for the publication queued with the judging, and the retry's number for one the recovery queued, because only a retry is dropped when its head is superseded or its verdict published meanwhile.
    public function __construct(
        public string $roundId,
        public ?int $retry = null,
    ) {
    }

    // Asked whether the number was ever set, because a message the release before queued is unserialized without the constructor, so reading its retry would throw.
    public function isRetry(): bool
    {
        return new ReflectionProperty(self::class, 'retry')->isInitialized($this) && null !== $this->retry;
    }
}
