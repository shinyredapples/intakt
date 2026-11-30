<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Override;

// Stands in for the probes, because a test must never reach the network; a test sets the answer, and the count shows whether anyone asked.
final class ScriptedConnectivity implements Connectivity
{
    public int $asked = 0;

    public function __construct(
        public Reachability $answer = Reachability::Online,
    ) {
    }

    #[Override]
    public function reachability(): Reachability
    {
        ++$this->asked;

        return $this->answer;
    }
}
