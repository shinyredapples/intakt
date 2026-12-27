<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The stored serializer writes and reads it, so the ledger row keeps the field names that say what each value is.
#[Exclude]
final readonly class BudgetHeadSettled
{
    public function __construct(
        public string $round,
        public string $project,
        public string $change,
        public ?string $head,
        public BudgetHeadOutcome $outcome,
    ) {
    }
}
