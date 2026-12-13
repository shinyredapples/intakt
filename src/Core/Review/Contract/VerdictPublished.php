<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Announced once the status the forge took is stored, so a view that shows the round's status (the board) can update without the Review module knowing the view.
final readonly class VerdictPublished
{
    public function __construct(
        public string $roundId,
    ) {
    }
}
