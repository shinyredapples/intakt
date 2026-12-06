<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudges;

final class RecordingNudges implements CiStartNudges
{
    /** @var list<string> */
    public array $nudged = [];

    public function nudge(ChangeId $change): void
    {
        $this->nudged[] = $change->value;
    }
}
