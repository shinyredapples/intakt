<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class HoldNotRecorded extends RuntimeException implements ReportableFailure
{
    public static function mainUnread(string $project): self
    {
        return new self(sprintf('main of project "%s" could not be read, so a move of it could not release the hold', $project));
    }

    public static function notAppended(string $project, string $reason): self
    {
        return new self(sprintf('the ledger did not record the hold of project "%s": %s', $project, $reason));
    }
}
