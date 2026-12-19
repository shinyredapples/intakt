<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A send-back carries only what the builder can act on its branch, the most severe first, because an entry only the owner settles waits on the owner as a Needs-you card instead (docs/design/05-architecture/07-reviews.md, owner-proved evidence); a rule, not a service.
#[Exclude]
final readonly class BuilderFeedback
{
    // The judge's entries come one per place already (OnePerPlace), so only the owner's are dropped; a stable sort keeps the panel order within one severity.
    /**
     * @param list<Finding> $actList
     *
     * @return list<Finding>
     */
    public function actListOf(array $actList): array
    {
        $builders = array_values(array_filter($actList, static fn (Finding $entry): bool => FixableBy::Developer === $entry->fixable_by));
        $order = array_flip(array_map(static fn (Severity $severity): string => $severity->value, Severity::cases()));
        usort($builders, static fn (Finding $one, Finding $other): int => $order[$one->severity->value] <=> $order[$other->severity->value]);

        return $builders;
    }

    // Not on an empty act list alone, because a request for changes without any entry stays the builder's to answer.
    /**
     * @param list<Finding> $actList
     */
    public function waitsOnlyOnTheOwner(array $actList): bool
    {
        return [] === $this->actListOf($actList)
            && array_any($actList, static fn (Finding $entry): bool => $entry->waitsOnTheOwner());
    }
}
