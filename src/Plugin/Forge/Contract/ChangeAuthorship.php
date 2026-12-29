<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Asked of the forge, because only the forge sets who created a change, and title, labels and branch are text others can shape: docs/architecture/handed-to-intakt.md
interface ChangeAuthorship
{
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isCreatedByIntakt(ChangeId $change): bool;

    // False while no Maintainer identity is configured, because then no account can be its own.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isCreatedByMaintainer(ChangeId $change): bool;

    // The forge's own dependency bot, because its pull request needs the owner's approval whatever it changes (docs/design/05-architecture/08-merge.md#dependency-bots).
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function isCreatedByDependencyBot(ChangeId $change): bool;
}
