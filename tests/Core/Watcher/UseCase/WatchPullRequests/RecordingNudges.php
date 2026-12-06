<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Plugin\Forge\Contract\CiStartNudge;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\OpenChange;

final class RecordingNudges implements CiStartNudges
{
    /** @var list<string> */
    public array $nudged = [];

    public CiStartNudge $outcome = CiStartNudge::Sent;

    // Run before the answer, so a test can fail the write or move the head while the nudge is under way.
    public ?Closure $during = null;

    public function nudge(OpenChange $head): CiStartNudge
    {
        $this->nudged[] = $head->id->value;

        if ($this->during instanceof Closure) {
            ($this->during)($head);
        }

        return $this->outcome;
    }
}
