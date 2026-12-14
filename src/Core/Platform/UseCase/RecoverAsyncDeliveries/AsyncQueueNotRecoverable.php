<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// The recovery refuses to run instead of guessing, because a wrong queue or a wrong exclusion would give back deliveries that are still live.
final class AsyncQueueNotRecoverable extends RuntimeException implements ReportableFailure
{
    public static function notOnDoctrine(): self
    {
        return new self('The async queue is not on a Doctrine transport, so it has no deliveries to recover.');
    }

    public static function unknownMessage(string $class): self
    {
        return new self(sprintf('The message class "%s" that recovery leaves to its redeliver timeout does not exist, so no delivery was given back.', $class));
    }
}
