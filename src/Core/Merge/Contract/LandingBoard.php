<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The waiting heads come marked blockers first, then oldest ready first, and leave the holder out, because that is the order they take the slot in.
#[Exclude]
final readonly class LandingBoard
{
    /**
     * @param list<LandingHead> $waiting
     */
    public function __construct(
        public ?LandingHead $holder,
        public array $waiting,
    ) {
    }

    public static function empty(): self
    {
        return new self(null, []);
    }

    // The approved head while the change is listed at the merge its landing turn made of it, because every review, ask and approval names that head; any other commit is its own.
    public function reviewedHeadOf(ChangeId $change, CommitId $listed): CommitId
    {
        $holder = $this->holder;
        if (!$holder?->merge instanceof CommitId || !$holder->merge->equals($listed)) {
            return $listed;
        }

        return ChangeAddress::sameChange($holder->change->value, $change->value) ? $holder->head : $listed;
    }
}
