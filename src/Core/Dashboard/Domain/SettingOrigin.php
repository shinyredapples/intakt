<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Where a value in force comes from, so the owner knows which file or variable to edit to change it.
enum SettingOrigin: string
{
    case Default = 'default';
    case ProjectFile = 'project_file';
    case Config = 'config';

    public function words(): string
    {
        return match ($this) {
            self::Default => 'Default',
            self::ProjectFile => 'Project file',
            self::Config => 'Config',
        };
    }
}
