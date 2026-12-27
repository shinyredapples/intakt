<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The due catch-up with the account its next run must avoid, because the room check and the review must both keep off it.
#[Exclude]
final readonly class CatchUpAttempt
{
    // The first run and one retry, because a review that failed on two accounts is no fault of an account and needs a person.
    private const int AUTOMATIC_RUNS = 2;

    public function __construct(
        public CatchUpDue $due,
        // The failed run's account key; null for a first run and after a run that asked no account, because neither leaves one to avoid.
        public ?string $except = null,
    ) {
    }

    // Null once nothing is left to start. A run whose row cannot be read closes the catch-up, because it may hold a verdict and a review nobody asked for costs an account.
    /**
     * @param list<CatchUpEnded|null> $runs
     */
    public static function after(CatchUpDue $due, array $runs): ?self
    {
        if (count($runs) >= self::AUTOMATIC_RUNS || array_any($runs, static fn (?CatchUpEnded $run): bool => !$run instanceof CatchUpEnded || !$run->failed())) {
            return null;
        }

        return new self($due, array_last($runs)?->account);
    }
}
