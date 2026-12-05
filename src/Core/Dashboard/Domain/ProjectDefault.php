<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

final readonly class ProjectDefault
{
    /**
     * @param list<ProjectOverride> $overrides
     */
    public function __construct(
        public SettingInForce $default,
        public array $overrides,
    ) {
    }
}
