<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Contract;

// The id names one stored entry, so a page can ask to delete exactly that one without sending the finding back.
final readonly class SettledEntry
{
    public function __construct(
        public string $id,
        public SettledFinding $finding,
    ) {
    }
}
