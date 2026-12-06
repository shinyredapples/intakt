<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

// One per forge plugin, each deciding from the project's watch section whether the project lives on its forge, because `ForgeBranches` is bound to one repository and a restore names only a project.
#[AutoconfigureTag]
interface ProjectForgeBranches
{
    /**
     * @throws ForgeReadFailed
     */
    public function of(string $project): ?ForgeBranches;
}
