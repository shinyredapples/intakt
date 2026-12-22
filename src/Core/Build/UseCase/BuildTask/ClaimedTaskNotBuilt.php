<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Throwable;

// Unrecoverable, because a build is never retried by the queue: a retry would start the whole build again in a new clone, and a missing setting stays missing.
final class ClaimedTaskNotBuilt extends RuntimeException implements ReportableFailure, UnrecoverableExceptionInterface
{
    private function __construct(
        string $message,
        // The end the slot is still to be released with; null once its release was queued, because a second release could overtake the first and store another end.
        public readonly ?BuildEnd $unreleased,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public static function withoutRepository(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('%s did not start: the project has no github entry in its watch section, so the build has no remote.', self::named($claimed)), BuildEnd::NotStarted);
    }

    public static function withoutImage(BuildClaimedTask $claimed): self
    {
        return new self(sprintf('%s did not start: the project has no job image; give it a review_job section with an image.', self::named($claimed)), BuildEnd::NotStarted);
    }

    // Not started, because the remote is refused before the run reads, records or pushes anything.
    public static function refused(BuildClaimedTask $claimed, PushRemoteRefused $refused): self
    {
        return new self(sprintf('%s stopped: %s', self::named($claimed), $refused->getMessage()), null, $refused);
    }

    public static function stopped(BuildClaimedTask $claimed, Throwable $failure, ?Throwable $unread = null): self
    {
        $ledger = $unread instanceof Throwable ? '; the ledger could not be read after it: '.$unread->getMessage() : '';

        return new self(sprintf('%s stopped: %s%s', self::named($claimed), $failure->getMessage(), $ledger), null, $failure);
    }

    public static function keepingItsSlot(BuildClaimedTask $claimed, BuildEnd $end, Throwable $failure): self
    {
        return new self(sprintf('%s ended, but the release of its slot could not be queued: %s', self::named($claimed), $failure->getMessage()), $end, $failure);
    }

    // The reason the build stopped stays in the message, because the failed queue keeps only one previous exception, the mark's.
    public static function unmarked(BuildClaimedTask $claimed, Throwable $failure, ?self $stop): self
    {
        $ended = $stop?->getMessage() ?? self::named($claimed).' ran';

        return new self(sprintf('%s, but its end could not be recorded, so it is not retried: %s', $ended, $failure->getMessage()), $stop?->unreleased, $failure);
    }

    // Keeps what stopped the build as its cause, because the failed queue keeps only one previous exception.
    public function withItsSlotKept(BuildEnd $end, Throwable $failure): self
    {
        return new self(sprintf('%s; the release of its slot could not be queued: %s', $this->getMessage(), $failure->getMessage()), $end, $this->getPrevious());
    }

    private static function named(BuildClaimedTask $claimed): string
    {
        return sprintf('The build of issue %d of project "%s" in slot %d', $claimed->issue, $claimed->project, $claimed->slot);
    }
}
