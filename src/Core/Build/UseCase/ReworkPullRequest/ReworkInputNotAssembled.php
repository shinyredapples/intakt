<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class ReworkInputNotAssembled extends RuntimeException implements ReportableFailure
{
    public static function noTask(ReworkRequest $request): self
    {
        return new self(sprintf('No open task is recorded for pull request %d of project "%s", so the Developer has no task text; the pull request step of its build run names the task.', $request->number, $request->project));
    }

    public static function noBranch(ReworkRequest $request): self
    {
        return new self(sprintf('No branch is recorded for pull request %d of project "%s", so there is no head to build on; the push that opened it records its branch.', $request->number, $request->project));
    }

    public static function notRecorded(ReworkRequest $request, string $reason): self
    {
        return new self(sprintf('The ledger did not record the rework input of pull request %d of project "%s": %s', $request->number, $request->project, $reason));
    }
}
