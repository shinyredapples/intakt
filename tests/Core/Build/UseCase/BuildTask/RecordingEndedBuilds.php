<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\EndedBuilds;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\Messenger\Exception\TransportException;

// Keeps each release as the claim and the end it named, without a queue; a test can make the next sends fail.
final class RecordingEndedBuilds implements EndedBuilds
{
    /** @var list<array{SlotClaim, BuildEnd}> */
    public array $releases = [];

    public int $failingSends = 0;

    #[Override]
    public function release(SlotClaim $claim, BuildEnd $end): void
    {
        if (0 < $this->failingSends) {
            --$this->failingSends;

            throw new TransportException('The transport refused the send.');
        }

        $this->releases[] = [$claim, $end];
    }
}
