<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface RoundsInProgress
{
    // The started rounds that may still be judged; a round judged, failed or past its upper wait has ended, so a head waiting for CI or a queued reviewer is not counted.
    public function count(): int;
}
