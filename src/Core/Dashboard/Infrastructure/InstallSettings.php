<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\BranchCleanup\Contract\BranchCleanupServices;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\Contract\Setback;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\ModelPrice;
use Intakt\Core\Dashboard\Domain\ProjectDefault;
use Intakt\Core\Dashboard\Domain\ProjectOverride;
use Intakt\Core\Dashboard\Domain\SettingInForce;
use Intakt\Core\Dashboard\Domain\SettingOrigin;
use Intakt\Core\Dashboard\Domain\SettingsInForce;
use Intakt\Core\Disk\Contract\DiskServices;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubWorkSource\Contract\WorkLabels;
use Intakt\Plugin\PhpLanguage\Contract\PhpLanguageServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The values come from the compiled container, because those are the ones in force until the cache is cleared, whatever the file says now.
final readonly class InstallSettings
{
    private const string NO_PATHS = 'None listed';

    /**
     * @param list<list<string>>                                                                              $fileKeys
     * @param array<string, float>                                                                            $ceilings
     * @param array<string, array{input: float, output: float}>                                               $prices
     * @param list<string>                                                                                    $trustedVendors
     * @param list<string>                                                                                    $packageTypes
     * @param array<array-key, array{eligibility_label: string}>                                              $watched
     * @param array<array-key, array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}> $routing
     * @param array<array-key, list<string>>                                                                  $protectedPaths
     * @param array<array-key, int>                                                                           $sizeLimits
     * @param array<array-key, array{clean_other_branches: bool, keep_branches: list<string>}>                $branchCleanups
     */
    public function __construct(
        private DashboardHost $host,
        #[Autowire(param: ReviewServices::PROJECT_FILE)]
        private string $projectFile,
        #[Autowire(param: DashboardServices::PROJECT_FILE_VARIABLE)]
        private ?string $projectFileVariable,
        #[Autowire(param: DashboardServices::PROJECT_FILE_KEYS)]
        private array $fileKeys,
        #[Autowire(param: BudgetServices::CEILINGS)]
        private array $ceilings,
        #[Autowire(param: BudgetServices::PRICES)]
        private array $prices,
        #[Autowire(param: BudgetServices::PRICE_DATE)]
        private ?string $priceDate,
        #[Autowire(param: GitHubForgeServices::RESERVE_PERCENT)]
        private int $reservePercent,
        #[Autowire(param: ReviewServices::CONVERSATION_DAYS)]
        private ?int $conversationDays,
        #[Autowire(param: DiskServices::MIN_FREE_BYTES)]
        private int $minFreeBytes,
        #[Autowire(param: DiskServices::MIN_FREE_INODES)]
        private int $minFreeInodes,
        #[Autowire(param: MaintainerServices::URGENT_SHARE)]
        private float $urgentShare,
        #[Autowire(param: PhpLanguageServices::TRUSTED_VENDORS)]
        private array $trustedVendors,
        #[Autowire(param: PhpLanguageServices::PACKAGE_TYPES)]
        private array $packageTypes,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $watched,
        #[Autowire(param: BuildServices::ROUTING)]
        private array $routing,
        #[Autowire(param: GitServices::PROTECTED_PATHS)]
        private array $protectedPaths,
        #[Autowire(param: ReviewServices::SIZE_LIMITS)]
        private array $sizeLimits,
        #[Autowire(param: BranchCleanupServices::PROJECTS)]
        private array $branchCleanups,
    ) {
    }

    public function inForce(): SettingsInForce
    {
        return new SettingsInForce(
            new SettingInForce((string) $this->host->port(), SettingOrigin::Config),
            new SettingInForce($this->projectFile, null === $this->projectFileVariable ? SettingOrigin::Default : SettingOrigin::Config),
            $this->ceiling(UsageWindow::FiveHour),
            $this->ceiling(UsageWindow::Weekly),
            $this->fromFile($this->reservePercent.'%', 'github', 'reserve_percent'),
            $this->fromFile($this->conversationsKept(), 'retention', 'conversation_days'),
            $this->priceList(),
            $this->modelPrices(),
            $this->fromFile($this->bytes($this->minFreeBytes), 'disk', 'min_free_bytes'),
            $this->fromFile(number_format($this->minFreeInodes).' files', 'disk', 'min_free_inodes'),
            $this->fromFile($this->percent($this->urgentShare * 100), 'maintainer', 'urgent_share'),
            $this->fromFile($this->listed($this->trustedVendors), 'composer_policy', 'trusted_vendors'),
            $this->fromFile($this->listed($this->packageTypes), 'composer_policy', 'package_types'),
            $this->perProject(WorkLabels::ELIGIBILITY, array_map(static fn (array $watch): string => $watch['eligibility_label'], $this->watched), 'watch', 'eligibility_label'),
            $this->perProject(BuildRouting::DEFAULT_TIER->value, array_map(static fn (array $build): string => $build['tier'], $this->routing), 'build', 'tier'),
            $this->perProject(self::NO_PATHS, array_map(fn (array $build): string => $this->listed($build['sensitive_paths']), $this->routing), 'build', 'sensitive_paths'),
            $this->perProject($this->listed(array_column(Setback::cases(), 'value')), array_map(fn (array $build): string => $this->listed($build['escalate_on'], 'Never'), $this->routing), 'build', 'escalate_on'),
            $this->perProject(self::NO_PATHS, array_map($this->listed(...), $this->protectedPaths), 'protected_paths'),
            $this->perProject($this->characters(ReviewSizeLimit::DEFAULT_CHARACTERS), array_map($this->characters(...), $this->sizeLimits), 'review_size_limit'),
            $this->perProject('Off', array_map(static fn (array $cleanup): string => $cleanup['clean_other_branches'] ? 'On' : 'Off', $this->branchCleanups), 'clean_other_branches'),
            $this->perProject(self::NO_PATHS, array_map(fn (array $cleanup): string => $this->listed($cleanup['keep_branches']), $this->branchCleanups), 'keep_branches'),
        );
    }

    private function ceiling(UsageWindow $window): SettingInForce
    {
        return $this->fromFile($this->percent($this->ceilings[$window->value]), 'budget', 'ceilings', $window->value);
    }

    private function fromFile(string $value, string ...$key): SettingInForce
    {
        return new SettingInForce($value, $this->fileSets(...$key) ? SettingOrigin::ProjectFile : SettingOrigin::Default);
    }

    private function fileSets(string ...$key): bool
    {
        return in_array($key, $this->fileKeys, true);
    }

    private function conversationsKept(): string
    {
        return match ($this->conversationDays) {
            null => 'Forever',
            1 => '1 day',
            default => $this->conversationDays.' days',
        };
    }

    private function priceList(): SettingInForce
    {
        $models = count($this->prices);
        $value = 0 === $models ? 'None' : sprintf('%d %s, %s', $models, 1 === $models ? 'model' : 'models', null === $this->priceDate ? 'price date unknown' : 'prices of '.$this->priceDate);

        return new SettingInForce($value, $this->fileSets('budget', 'prices') || $this->fileSets('budget', 'price_date') ? SettingOrigin::ProjectFile : SettingOrigin::Default);
    }

    /**
     * @return list<ModelPrice>
     */
    private function modelPrices(): array
    {
        $prices = [];
        foreach ($this->prices as $model => $rates) {
            $prices[] = new ModelPrice($model, sprintf('$%s input, $%s output per million tokens', $this->amount($rates['input']), $this->amount($rates['output'])));
        }

        return $prices;
    }

    private function bytes(int $bytes): string
    {
        foreach (['GiB' => 1024 ** 3, 'MiB' => 1024 ** 2, 'KiB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return $this->amount($bytes / $size).' '.$unit;
            }
        }

        return $bytes.' bytes';
    }

    private function percent(float $share): string
    {
        return $this->amount($share).'%';
    }

    // At most two decimals and no trailing zeros, so 90.0 reads 90 and a third reads 33.33.
    private function amount(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }

    /**
     * @param list<string> $entries
     */
    private function listed(array $entries, string $none = self::NO_PATHS): string
    {
        return [] === $entries ? $none : implode(', ', $entries);
    }

    /**
     * @param array<array-key, string> $values
     */
    private function perProject(string $default, array $values, string ...$keyInProject): ProjectDefault
    {
        $overrides = [];
        foreach ($values as $project => $value) {
            if ($this->fileSets('projects', (string) $project, ...$keyInProject)) {
                $overrides[] = new ProjectOverride((string) $project, $value);
            }
        }

        return new ProjectDefault(new SettingInForce($default, SettingOrigin::Default), $overrides);
    }

    private function characters(int $count): string
    {
        return number_format($count).' characters';
    }
}
