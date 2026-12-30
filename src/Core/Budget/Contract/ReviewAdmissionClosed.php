<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Reportable, because it is a wait and not a fault of the round that asked: the dashboard shows the message, and a queued re-review or build comes back later.
final class ReviewAdmissionClosed extends RuntimeException implements ReportableFailure
{
    // One text for every door, so the watcher and the dashboard say the same thing.
    public const string BY_A_DEPLOY = 'A deploy found the install idle and holds new review rounds back until its drain is lifted, so no round starts now.';

    public const string WHILE_ANOTHER_START_COUNTS = 'Another round start is counting the review slots, so this one starts no round now.';

    public static function byADeploy(): self
    {
        return new self(self::BY_A_DEPLOY);
    }

    public static function whileAnotherStartCounts(): self
    {
        return new self(self::WHILE_ANOTHER_START_COUNTS);
    }

    public static function unknown(ReviewAdmissionUnknown $unknown): self
    {
        return new self(sprintf('Whether a deploy holds review rounds back cannot be read, so no round starts now: %s', $unknown->getMessage()), 0, $unknown);
    }
}
