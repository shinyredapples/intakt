<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use NoDiscard;

interface CatchUpStates
{
    // Those still to run first, in the order they run, then the others by the newest merge, because finished ones only pile up.
    /**
     * @return list<CatchUpState>
     */
    #[NoDiscard]
    public function queueFirst(): array;
}
