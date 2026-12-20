<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Verdict;

// Evidence the task leaves to the owner is never the builder's to produce, so plain code routes a finding that asks for it to the owner whatever the model gave it, keeping its severity so the head waits on the owner instead of going back (docs/design/05-architecture/07-reviews.md, owner-proved evidence).
final readonly class OwnerEvidence
{
    public function applyToVerdict(Verdict $verdict): Verdict
    {
        return $verdict->withFindings(array_map($this->applyTo(...), $verdict->findings));
    }

    private function applyTo(Finding $finding): Finding
    {
        return $finding->namesOwnerEvidence() ? $finding->withFixableBy(FixableBy::Owner) : $finding;
    }
}
