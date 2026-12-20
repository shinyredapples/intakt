<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Verdict;

// After the goalpost rule, because it carries over only the severity: a repeat that drops the proposal or owner-evidence marker, or names the builder, must not put the owner's finding on the builder's act list. On every lane, because Code reviewers are shown the writer's open proposals too.
final readonly class OwnerRouting
{
    public function __construct(
        private OwnerEvidence $evidence = new OwnerEvidence(),
    ) {
    }

    /**
     * @param list<Finding> $open
     */
    public function keptOn(Verdict $verdict, array $open): Verdict
    {
        $owners = $this->openOwnerFindings($open);

        $kept = $verdict->withFindings(array_map(
            static fn (Finding $finding): Finding => $finding->repeat && isset($owners[$finding->id]) ? $finding->withRoutingOf($owners[$finding->id]) : $finding,
            $verdict->findings,
        ));

        return $this->evidence->applyToVerdict($kept);
    }

    /**
     * @param list<Finding> $open
     *
     * @return array<string, Finding>
     */
    private function openOwnerFindings(array $open): array
    {
        $owners = [];
        foreach ($open as $finding) {
            if ($finding->proposesToOwner() || $finding->asksTheOwnerForEvidence()) {
                $owners[$finding->id] = $finding;
            }
        }

        return $owners;
    }
}
