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

    // Every reviewer a change could reach, on every tier it can run on, because a reader that reports the configuration has no change to ask about.
    /**
     * @return list<PanelReviewer>
     *
     * @throws PanelNotConfigured
     */
    public function reachableReviewers(string $project): array;
}
