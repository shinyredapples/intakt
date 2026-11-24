<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Every install setting the Settings page shows, as the running install holds it.
final readonly class SettingsInForce
{
    public function __construct(
        public SettingInForce $port,
        public string $projectFile,
        public SettingInForce $fiveHourCeiling,
        public SettingInForce $weeklyCeiling,
        public SettingInForce $githubReserve,
        public SettingInForce $conversationsKept,
        public SettingInForce $prices,
        public ProjectDefault $issueLabel,
        public ProjectDefault $buildTier,
        public ProjectDefault $protectedFiles,
    ) {
    }
}
