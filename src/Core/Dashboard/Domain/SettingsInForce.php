<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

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
