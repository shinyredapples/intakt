<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Symfony\Component\Lock\LockInterface;

// Names the drain row one deploy placed, so its end touches no drain the owner placed; its end moment bounds the deploy's command, so the command never runs past the drain. The lock is held while the deploy and every process it started live, so an undrain tells a running deploy's drain from one whose process was replaced.
final readonly class DeployDrain
{
    public function __construct(
        public int $position,
        public DateTimeImmutable $until,
        public LockInterface $running,
    ) {
    }
}
