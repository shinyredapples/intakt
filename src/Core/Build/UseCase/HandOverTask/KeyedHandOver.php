<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

// The task with the key read under its lock, because every step after the read must use that same key.
final readonly class KeyedHandOver
{
    public function __construct(
        public HandedOverTask $task,
        public string $key,
    ) {
    }
}
