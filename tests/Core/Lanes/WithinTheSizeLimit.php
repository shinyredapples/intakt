<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes;

use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// A stub cannot return an enum case, and most tests care about no size at all.
final readonly class WithinTheSizeLimit implements PushedHeadSizing
{
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening
    {
        return PushedHeadScreening::Within;
    }
}
