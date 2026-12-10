<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class Change
{
    public function __construct(
        public ChangeId $id,
        public CommitRange $commits,
        public Diff $diff,
        // The base's tip as the read resolved it, when the forge knows it, so a later check of the same read tests ancestry against the base and not one of several merge bases (#4724).
        public ?CommitId $baseTip = null,
    ) {
    }
}
