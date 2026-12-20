<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Psr\Log\AbstractLogger;
use Stringable;

// Keeps only the level of each line, because the hold's tests judge how loudly it logs, not what it says.
final class HoldLog extends AbstractLogger
{
    /** @var list<mixed> */
    public array $levels = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->levels[] = $level;
    }
}
