<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\Verdict;

final readonly class VendorReview
{
    // The substitute is set only when another model than the tier's own answered, because that owes the reviewer a catch-up review; its model goes with it, because the ledger cannot tell which of a provider's models answered. The fallback pair is set only when the same model answered under another name (a pinned router fallback), because that owes no catch-up but the ledger must still say which router provider answered and for which configured one.
    public function __construct(
        public Verdict $verdict,
        public ?Provider $substitute = null,
        public ?string $substituteModel = null,
        public ?string $fallbackModel = null,
        public ?string $fallbackFor = null,
    ) {
    }

    // The rest stays, because which model answered does not change with what Intakt counts of its answer.
    public function withVerdict(Verdict $verdict): self
    {
        return clone ($this, ['verdict' => $verdict]);
    }
}
