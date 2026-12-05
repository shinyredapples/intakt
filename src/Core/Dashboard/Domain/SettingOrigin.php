<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Where a value comes from, so the owner knows what to edit.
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
