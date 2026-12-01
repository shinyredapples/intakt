<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Override;

// Runs a change of another worker inside record(), or inside the first ranking after it, so a race has one forced order.
final class RankingWithAChangeInside implements AccountRanking
{
    private bool $isRecorded = false;

    public function __construct(private readonly AccountRanking $ranking, private readonly ?Closure $record, private ?Closure $rankAgain)
    {
    }

    #[Override]
    public function rank(array $accounts): RankedAccounts
    {
        $ranked = $this->ranking->rank($accounts);
        if ($this->isRecorded && $this->rankAgain instanceof Closure) {
            ($this->rankAgain)();
            $this->rankAgain = null;
        }

        return $ranked;
    }

    #[Override]
    public function record(RankedAccounts $ranked): void
    {
        $this->ranking->record($ranked);
        $this->isRecorded = true;
        if ($this->record instanceof Closure) {
            ($this->record)();
        }
    }
}
