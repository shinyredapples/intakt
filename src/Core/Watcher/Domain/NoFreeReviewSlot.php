<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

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
        return new self('Another round start is counting the review slots, so this one starts no round now.');
    }

    public static function whileADeployRuns(): self
    {
        return new self('A deploy found the install idle and holds new review rounds back until its drain is lifted, so no round starts now.');
    }

    public static function whileDeployAdmissionIsUnknown(Throwable $unknown): self
    {
        return new self(sprintf('Whether a deploy holds review rounds back cannot be read, so no round starts now: %s', $unknown->getMessage()), 0, $unknown);
    }
}
