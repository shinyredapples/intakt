<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface Panels
{
    /**
     * @throws PanelNotConfigured
     * @throws GlobCannotBeEvaluated
     */
    public function panelForChange(string $project, ChangeDescription $change): Panel;

    // Every reviewer a change could reach, each with every tier it can run on (its own, or a change label's), for a reader that reports the configuration and has no change.
    /**
     * @return list<PanelReviewer>
     *
     * @throws PanelNotConfigured
     */
    public function reachableReviewers(string $project): array;
}
