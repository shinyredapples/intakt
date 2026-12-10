<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Throwable;

// Unrecoverable, because a build is never retried by the queue: a retry would start the whole build again in a new clone, and a missing setting stays missing.
final class ClaimedTaskNotBuilt extends RuntimeException implements ReportableFailure, UnrecoverableExceptionInterface
{
    public static function withoutRepository(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('%s did not start: the project has no github entry in its watch section, so the build has no remote.', self::named($claimed)));
    }

    public static function withoutImage(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('%s did not start: the project has no job image; give it a review_job section with an image.', self::named($claimed)));
    }

    public static function stopped(BuildClaimedTask $claimed, Throwable $failure, ?Throwable $unread = null): self
    {
        $ledger = $unread instanceof Throwable ? '; the ledger could not be read after it: '.$unread->getMessage() : '';

        return new self(sprintf('%s stopped: %s%s', self::named($claimed), $failure->getMessage(), $ledger), previous: $failure);
    }

    // The reason the build stopped stays in the message, because the failed queue keeps only one previous exception, the mark's.
    public static function unmarked(BuildClaimedTask $claimed, Throwable $failure, ?Throwable $stop): self
    {
        $ended = $stop instanceof Throwable ? 'stopped ('.$stop->getMessage().')' : 'ran';

        return new self(sprintf('%s %s, but its end could not be recorded, so it is not retried: %s', self::named($claimed), $ended, $failure->getMessage()), previous: $failure);
    }

    private static function named(BuildClaimedTask $claimed): string
    {
        return sprintf('The build of issue %d of project "%s" in slot %d', $claimed->issue, $claimed->project, $claimed->slot);
    }
}
