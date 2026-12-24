<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Asks about the base of an earlier moment, unlike HoldsBaseAt, because the base often moves while CI runs, and a red run is judged by the base it could see (#5862).
final readonly class HeldBaseWhen implements QueryMessage
{
    public function __construct(
        public ChangeSource $source,
        public ChangeId $change,
        public CommitId $head,
        // The base's commit as the forge named it, because a clone an outside job fetches can be older than the forge.
        public CommitId $named,
        public DateTimeImmutable $at,
    ) {
    }
}
