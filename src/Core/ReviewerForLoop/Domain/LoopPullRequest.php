<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LoopPullRequest
{
    public function __construct(
        private PastPullRequest $pull,
        private LoopHeads $heads,
        // Of Intakt's reviews that counted for the loop, because the ledger holds nothing else the loop spent.
        public TaskTokens $tokens,
    ) {
    }

    /**
     * @return list<int>
     */
    public function tasks(): array
    {
        return [...$this->pull->closes];
    }

    public function openedAt(): DateTimeImmutable
    {
        return $this->pull->openedAt;
    }

    public function mergedAt(): ?DateTimeImmutable
    {
        return $this->pull->mergedAt;
    }

    /**
     * @return list<string>
     */
    public function causesHandedOverIn(Week $week): array
    {
        return $this->heads->causesHandedOverIn($week);
    }

    // A pull request closed before the week cannot be sent back in it, so what is unknown of it leaves the week's count exact.
    public function couldGoBackIn(Week $week): bool
    {
        return $week->endsAfter($this->pull->openedAt) && (!$this->pull->closedAt instanceof DateTimeImmutable || $this->pull->closedAt >= $week->from);
    }

    // Only a minimum without a review that counted for the loop, because then the loop's own reviewers decided and nothing here records what they said.
    /**
     * @param Closure(DateTimeImmutable): bool $counts
     * @param Closure(DateTimeImmutable): bool $isByThen
     */
    public function sendBacks(Closure $counts, Closure $isByThen): RecordedCount
    {
        $sendBacks = count(array_filter($this->heads->reworks(), $counts));
        $reviewedAt = $this->heads->reviewedAt();

        return $reviewedAt instanceof DateTimeImmutable && $isByThen($reviewedAt) ? RecordedCount::exactly($sendBacks) : RecordedCount::atLeast($sendBacks);
    }
}
