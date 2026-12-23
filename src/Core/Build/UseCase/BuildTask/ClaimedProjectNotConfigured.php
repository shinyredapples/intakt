<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

// Unrecoverable, because a missing setting stays missing. Not a ClaimedTaskNotBuilt, because nothing ran and no release was tried, so it keeps no end that a claim marked by another delivery could still be released with.
final class ClaimedProjectNotConfigured extends RuntimeException implements ReportableFailure, UnrecoverableExceptionInterface
{
    public static function withoutRepository(BuildClaimedTask $claimed): self
    {
        return self::because($claimed, 'the project has no github entry in its watch section, so the build has no remote.');
    }

    public static function withoutImage(BuildClaimedTask $claimed): self
    {
        return self::because($claimed, 'the project has no job image; give it a review_job section with an image.');
    }

    private static function because(BuildClaimedTask $claimed, string $reason): self
    {
        return new self(sprintf('The build of issue %d of project "%s" in slot %d did not start: %s', $claimed->issue, $claimed->project, $claimed->slot, $reason));
    }
}
