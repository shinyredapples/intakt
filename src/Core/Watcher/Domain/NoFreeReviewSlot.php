<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use RuntimeException;
use Throwable;

// A wait, not a failure: the admitted head stays queued and due, so a later tick admits it again once a round ends.
final class NoFreeReviewSlot extends RuntimeException
{
    public static function whileFull(int $slots): self
    {
        return new self(sprintf('Every one of the %d review slots holds a round, so no round starts now.', $slots));
    }

    public static function whileAnotherStartCounts(): self
    {
        return new self(ReviewAdmissionClosed::WHILE_ANOTHER_START_COUNTS);
    }

    public static function whileADeployRuns(): self
    {
        return new self(ReviewAdmissionClosed::BY_A_DEPLOY);
    }

    public static function whileDeployAdmissionIsUnknown(Throwable $unknown): self
    {
        return new self(sprintf('Whether a deploy holds review rounds back cannot be read, so no round starts now: %s', $unknown->getMessage()), 0, $unknown);
    }
}
