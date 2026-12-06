<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class TaskNotHandedOver extends RuntimeException implements ReportableFailure
{
    public static function notRecorded(string $project, int $task, string $reason): self
    {
        return new self(sprintf('The ledger did not record the hand-over of issue %d of project "%s": %s', $task, $project, $reason));
    }

    public static function notFinished(string $project, int $task, string $reason): self
    {
        return new self(sprintf('The hand-over of issue %d of project "%s" stopped; running it again finishes it: %s', $task, $project, $reason));
    }
}
