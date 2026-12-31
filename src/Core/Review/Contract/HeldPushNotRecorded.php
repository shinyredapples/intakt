<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class HeldPushNotRecorded extends RuntimeException implements ReportableFailure
{
    public static function of(HeldPush $push, string $reason): self
    {
        return new self(sprintf('The wait for the push approval of %s could not be recorded: %s', $push->commit, $reason));
    }
}
