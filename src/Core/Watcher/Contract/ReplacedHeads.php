<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Doctrine\DBAL\Exception;

// Asked of the watcher, because a moved head marks only the watcher's record of the round, and the round Review stores says nothing of the move.
interface ReplacedHeads
{
    // True only for a round the watcher found stale because its pull request moved to another head whose changes its verdicts do not cover. False for a clean merge of main that keeps the verdicts, for a round withdrawn for another reason, and for a round the watcher did not start or whose record a returning head replaced.
    /**
     * @throws Exception
     */
    public function wasReplaced(string $roundId): bool;
}
