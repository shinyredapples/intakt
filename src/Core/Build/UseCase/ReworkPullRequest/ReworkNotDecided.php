<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class ReworkNotDecided extends RuntimeException implements ReportableFailure
{
    public static function busy(ReworkRequest $request): self
    {
        return new self(sprintf('Another rework decision of pull request %d of project "%s" is running; run the command again once it ended.', $request->number, $request->project));
    }

    // The cause's own message, because Symfony's Lock wraps it in one that names only the lock.
    public static function runLockFailed(ReworkRequest $request, Throwable $failure): self
    {
        $cause = $failure->getPrevious() ?? $failure;

        return new self(sprintf('Whether another rework run of pull request %d of project "%s" is going cannot be read: %s', $request->number, $request->project, $cause->getMessage()), 0, $failure);
    }

    public static function moved(ReworkRequest $request): self
    {
        return new self(sprintf('Pull request %d of project "%s" closed or moved to another head while it was checked; run the command again.', $request->number, $request->project));
    }

    public static function budgetUnread(ReworkRequest $request): self
    {
        return new self(sprintf('The review budget of pull request %d of project "%s" cannot be read, so it may have handed the task over; the rework waits until its review rounds read again.', $request->number, $request->project));
    }

    public static function sizeUnread(ReworkRequest $request, ?Throwable $failure = null): self
    {
        $reason = $failure instanceof Throwable ? ' '.$failure->getMessage() : '';

        return new self(sprintf('The size of the head of pull request %d of project "%s" cannot be measured, so it may be past the split tier; the rework waits until its whole change can be read.%s', $request->number, $request->project, $reason), 0, $failure);
    }

    public static function notRecorded(ReworkRequest $request, string $reason): self
    {
        return new self(sprintf('The ledger did not record the rework decision of pull request %d of project "%s": %s', $request->number, $request->project, $reason));
    }
}
