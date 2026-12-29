<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The one thing that holds a stalled blocker. The finding is text and no Finding, because the owner action shows what held the blocker when it was raised, also after a later review changed the findings.
#[Exclude]
final readonly class StallHold
{
    private function __construct(
        public HeldBy $by,
        public ?string $finding = null,
        // The finding's id in its review, because two findings can read alike on a card, above all once they are redacted and cut.
        public ?string $findingId = null,
    ) {
    }

    public static function ofFinding(string $finding, string $id): self
    {
        return new self(HeldBy::Finding, $finding, $id);
    }

    public static function missingApproval(): self
    {
        return new self(HeldBy::MissingApproval);
    }

    public static function redCheck(): self
    {
        return new self(HeldBy::RedCheck);
    }

    // A finding by its id alone, because another finding can carry the same words.
    public function isTheSameAs(self $other): bool
    {
        return $this->by === $other->by && $this->findingId === $other->findingId;
    }
}
