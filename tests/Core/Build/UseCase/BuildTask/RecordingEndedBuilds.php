<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\EndedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\Messenger\Exception\TransportException;

final class RecordingEndedBuilds implements EndedBuilds
{
    /** @var list<array{SlotClaim, BuildEnd}> */
    public array $releases = [];

    public int $failingSends = 0;

    public ?Closure $duringTheSend = null;

    #[Override]
    public function release(SlotClaim $claim, BuildEnd $end): void
    {
        if (0 < $this->failingSends) {
            --$this->failingSends;

            throw new TransportException('The transport refused the send.');
        }

        if ($this->duringTheSend instanceof Closure) {
            ($this->duringTheSend)();
        }

        $this->releases[] = [$claim, $end];
    }
}
