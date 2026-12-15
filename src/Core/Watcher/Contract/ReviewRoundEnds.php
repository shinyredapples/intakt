<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Doctrine\DBAL\Exception;

interface ReviewRoundEnds
{
    // Called inside the transaction that records the round's end on the install's database connection, so the round's review slot is free exactly when that end commits and a rollback keeps it held. By the round's id, so a late end never frees the slot of a newer round of the same head; a round already ended, or one the watcher did not start, changes nothing.
    /**
     * @throws Exception
     */
    public function ended(string $roundId): void;
}
