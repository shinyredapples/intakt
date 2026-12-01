<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

final readonly class SettingsInForce
{
    /**
     * @param list<ModelPrice> $modelPrices
     */
    public function __construct(
        public SettingInForce $port,
        public SettingInForce $projectFile,
        public SettingInForce $fiveHourCeiling,
        public SettingInForce $weeklyCeiling,
        public SettingInForce $githubReserve,
        public SettingInForce $conversationsKept,
        public SettingInForce $prices,
        public array $modelPrices,
        public SettingInForce $diskFreeSpace,
        public SettingInForce $diskFreeFiles,
        public SettingInForce $urgentShare,
        public SettingInForce $trustedVendors,
        public SettingInForce $packageTypes,
        public ProjectDefault $issueLabel,
        public ProjectDefault $buildTier,
        public ProjectDefault $sensitivePaths,
        public ProjectDefault $escalateOn,
        public ProjectDefault $protectedFiles,
        public ProjectDefault $reviewSizeLimit,
        public ProjectDefault $cleanOtherBranches,
        public ProjectDefault $keepBranches,
    ) {
    }
}
