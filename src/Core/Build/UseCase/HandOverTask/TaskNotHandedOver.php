<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class TaskNotHandedOver extends RuntimeException implements ReportableFailure
{
    public static function notAnIssue(string $project, int $task): self
    {
        return new self(sprintf('Issue %d of project "%s" is no issue number, so nothing was handed over.', $task, $project));
    }

    public static function busy(string $project, int $task): self
    {
        return new self(sprintf('Another hand-over of issue %d of project "%s" is running; the next try finishes it if it stops.', $task, $project));
    }

    public static function superseded(string $project, int $task): self
    {
        return new self(sprintf('The hand-over of issue %d of project "%s" was superseded: Intakt recorded a new build step since, so no label or comment was written.', $task, $project));
    }

    public static function notRecorded(string $project, int $task, string $reason): self
    {
        return new self(sprintf('The ledger did not record the hand-over of issue %d of project "%s": %s', $task, $project, $reason));
    }

    public static function otherRepository(string $project, int $task, string $configured): self
    {
        return new self(sprintf('The hand-over of issue %d of project "%s" stopped: its pull request is not of the repository "%s" the project names now, so no label or comment was written; a person finishes it.', $task, $project, $configured));
    }

    public static function notFinished(string $project, int $task, string $reason): self
    {
        return new self(sprintf('The hand-over of issue %d of project "%s" stopped; running it again finishes it: %s', $task, $project, $reason));
    }
}
