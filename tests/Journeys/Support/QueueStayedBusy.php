<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;

final class QueueStayedBusy extends RuntimeException
{
    public function __construct(float $seconds)
    {
        parent::__construct(sprintf('The queue still held a message after %d seconds, so a worker may still write for an earlier round and no round was opened.', $seconds));
    }
}
