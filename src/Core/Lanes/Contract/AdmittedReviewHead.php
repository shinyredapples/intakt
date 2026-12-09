<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Closure;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use NoDiscard;

// One head the review lane admitted, with the exact commit it was admitted on, so a caller never starts a round on another head of the change.
final readonly class AdmittedReviewHead
{
    /**
     * @param Closure(): bool $take
     */
    public function __construct(
        public string $project,
        public ChangeId $change,
        public CommitId $head,
        public AdmittedBy $by,
        private Closure $take,
    ) {
    }

    public function admits(string $project, OpenChange $open): bool
    {
        return $this->project === $project && $this->change->value === $open->id->value && $this->head->equals($open->head);
    }

    public function byAge(): bool
    {
        return AdmittedBy::Age === $this->by;
    }

    // Must run inside the round start's open transaction, because the head leaves the queue only with its round; false when a push, a hand-over, a newer look or a later turn overtook the admission, and then no round may start.
    #[NoDiscard]
    public function take(): bool
    {
        return ($this->take)();
    }
}
