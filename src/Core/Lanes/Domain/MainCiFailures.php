<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;

// Only a failure on main's pinned head from main's own run confirms a claim, because a pull request's head can print a summary of its own and an older head of main may have been fixed since (docs/design/05-architecture/08-merge.md#blockers).
final readonly class MainCiFailures
{
    /** @var list<string> */
    private array $gates;

    /**
     * @param list<FailedCiGate> $evidence
     */
    public function __construct(ForgeBranch $main, array $evidence)
    {
        $own = array_filter($evidence, static fn (FailedCiGate $failed): bool => $failed->head->hash === $main->head->hash
            && !$failed->origin->change instanceof ChangeId
            && !CiRunOrigin::isPullRequestEvent($failed->origin->event));

        $this->gates = array_values(array_unique(array_map(static fn (FailedCiGate $failed): string => $failed->gate, $own)));
    }

    public function isEmpty(): bool
    {
        return [] === $this->gates;
    }

    public function confirm(string $gate): bool
    {
        return in_array($gate, $this->gates, true);
    }
}
