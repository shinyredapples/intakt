<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// Read from the change_handed_to_intakt lines alone, because the watch tick appends one only after it decided from Intakt's own records and the forge's author: docs/architecture/handed-to-intakt.md
final readonly class HandedOverChanges
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function isHandedToIntakt(string $project, string $change): bool
    {
        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($project, $change), LedgerEventKind::ChangeHandedToIntakt) as $recorded) {
            if ($this->names($recorded, $project, $change)) {
                return true;
            }
        }

        return false;
    }

    // Canonical, because the forge takes an address with a trailing slash, a query or a fragment for the same pull request, and landing must not take it for one nobody handed over. Without letter case for every other address too, because the push names the repository as configured and the listing as the forge spells it.
    private function names(RecordedEvent $recorded, string $project, string $change): bool
    {
        $payload = PayloadFields::of($recorded);
        $named = $payload->text('change');

        return $project === $payload->text('project') && null !== $named && ChangeAddress::sameChange(strtolower($named), strtolower($change));
    }
}
