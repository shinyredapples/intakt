<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\Provider;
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
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ReviewerForLoopServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubWorkSource\Contract\WorkLabels;
use Intakt\Plugin\PhpLanguage\Contract\PhpLanguageServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The values come from the compiled container, because those are the ones in force until the cache is cleared, whatever the file says now.
final readonly class InstallSettings
{
    private const string NO_PATHS = 'None listed';
    private const string NOT_SET = 'Not set';

    /**
     * @param list<list<string>>                                                                                                                                                      $fileKeys
     * @param array<string, float>                                                                                                                                                    $ceilings
     * @param array<array-key, array{input: float, output: float, cache_read: float, cache_write: float}>                                                                             $prices
     * @param list<string>                                                                                                                                                            $trustedVendors
     * @param list<string>                                                                                                                                                            $packageTypes
     * @param array<array-key, array{repository: string, base: string, task: string, github?: string, eligibility_label: string}>                                                     $watched
     * @param array<array-key, array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}>                                                                         $routing
     * @param array<array-key, list<string>>                                                                                                                                          $protectedPaths
     * @param array<array-key, int>                                                                                                                                                   $sizeLimits
     * @param array<array-key, array{clean_other_branches: bool, keep_branches: list<string>}>                                                                                        $branchCleanups
     * @param array<string, list<string>>                                                                                                                                             $accounts
     * @param array{model: string, effort: string}|null                                                                                                                               $codex
     * @param array<array-key, array{tiers: array<string, array{provider: string, model: string, max_output: int, substitutes: list<array{provider: string, model: string}>}>}>       $tierProjects
     * @param array<array-key, array{quorum: string, reviewers: list<array{role: string, tier: string, provider: string}>, technical_writer?: array{tier: string, provider: string}}> $panels
     * @param array<array-key, string>                                                                                                                                                $jobImages
     * @param array<array-key, string>                                                                                                                                                $modes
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
        #[Autowire(param: AiServices::LISTED_ACCOUNTS)]
        private array $accounts,
        // Bound in config/packages/ai.php, because an attribute cannot call Provider::parameter(), which holds the parameter's name.
        private ?array $codex,
        #[Autowire(param: AiServices::PROJECTS)]
        private array $tierProjects,
        #[Autowire(param: ReviewServices::PANELS)]
        private array $panels,
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $jobImages,
        #[Autowire(param: ReviewerForLoopServices::MODES)]
        private array $modes,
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
            $this->fromFile($this->accountList(), 'accounts'),
            $this->fromFile(null === $this->codex ? 'Not set' : sprintf('%s, %s effort', $this->codex['model'], $this->codex['effort']), Provider::Codex->configKey()),
            $this->perProject(WorkLabels::ELIGIBILITY, array_map(static fn (array $watch): string => $watch['eligibility_label'], $this->watched), 'watch', 'eligibility_label'),
            $this->perProject(BuildRouting::DEFAULT_TIER->value, array_map(static fn (array $build): string => $build['tier'], $this->routing), 'build', 'tier'),
            $this->perProject(self::NO_PATHS, array_map(fn (array $build): string => $this->listed($build['sensitive_paths']), $this->routing), 'build', 'sensitive_paths'),
            $this->perProject($this->listed(array_column(Setback::cases(), 'value')), array_map(fn (array $build): string => $this->listed($build['escalate_on'], 'Never'), $this->routing), 'build', 'escalate_on'),
            $this->perProject(self::NO_PATHS, array_map($this->listed(...), $this->protectedPaths), 'protected_paths'),
            $this->perProject($this->characters(ReviewSizeLimit::DEFAULT_CHARACTERS), array_map($this->characters(...), $this->sizeLimits), 'review_size_limit'),
            $this->perProject('Off', array_map(static fn (array $cleanup): string => $cleanup['clean_other_branches'] ? 'On' : 'Off', $this->branchCleanups), 'clean_other_branches'),
            $this->perProject(self::NO_PATHS, array_map(fn (array $cleanup): string => $this->listed($cleanup['keep_branches']), $this->branchCleanups), 'keep_branches'),
            $this->perProject(self::NOT_SET, array_map($this->watchedAt(...), $this->watched), 'watch'),
            $this->perProject(self::NOT_SET, array_map($this->tierList(...), $this->tierProjects), 'tiers'),
            $this->perProject(self::NOT_SET, array_map($this->panel(...), $this->panels), 'review'),
            $this->perProject(self::NOT_SET, $this->jobImages, 'review_job'),
            $this->perProject(ProjectMode::Live->value, $this->modes, 'mode'),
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
            // Cast because PHP turns a numeric model name into an integer key; each rate exactly as configured, so $0.004 never reads $0.
            $prices[] = new ModelPrice((string) $model, sprintf('$%s input, $%s output, $%s cache read, $%s cache write per million tokens', $this->exact($rates['input']), $this->exact($rates['output']), $this->exact($rates['cache_read']), $this->exact($rates['cache_write'])));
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

    private function exact(float $rate): string
    {
        $written = (string) $rate;

        return str_contains($written, 'E') ? rtrim(rtrim(sprintf('%.15F', $rate), '0'), '.') : $written;
    }

    /**
     * @param list<string> $entries
     */
    private function listed(array $entries, string $none = self::NO_PATHS): string
    {
        return [] === $entries ? $none : implode(', ', $entries);
    }

    // Names and providers only, because a credential must never reach the page, not even masked.
    private function accountList(): string
    {
        $listed = [];
        foreach ($this->accounts as $provider => $names) {
            $listed[] = $provider.': '.implode(', ', $names);
        }

        return $this->listed($listed, 'None');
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

    /**
     * @param array{repository: string, base: string, task: string, github?: string, eligibility_label: string} $watch
     */
    private function watchedAt(array $watch): string
    {
        return sprintf('%s, base %s, task branch %s', $watch['repository'], $watch['base'], $watch['task']).(isset($watch['github']) ? ', GitHub '.$watch['github'] : '');
    }

    /**
     * @param array{tiers: array<string, array{provider: string, model: string, max_output: int, substitutes: list<array{provider: string, model: string}>}>} $project
     */
    private function tierList(array $project): string
    {
        $tiers = [];
        foreach ($project['tiers'] as $tier => $mapping) {
            $substitutes = array_map(static fn (array $substitute): string => $substitute['provider'].' '.$substitute['model'], $mapping['substitutes']);
            $tiers[] = sprintf('%s: %s %s, up to %s output tokens', $tier, $mapping['provider'], $mapping['model'], number_format($mapping['max_output'])).([] === $substitutes ? '' : ', then '.implode(', then ', $substitutes));
        }

        return implode('; ', $tiers);
    }

    /**
     * @param array{quorum: string, reviewers: list<array{role: string, tier: string, provider: string}>, technical_writer?: array{tier: string, provider: string}} $panel
     */
    private function panel(array $panel): string
    {
        $reviewers = array_map(static fn (array $reviewer): string => sprintf('%s (%s, %s)', $reviewer['role'], $reviewer['tier'], $reviewer['provider']), $panel['reviewers']);
        if (isset($panel['technical_writer'])) {
            $reviewers[] = sprintf('technical writer (%s, %s)', $panel['technical_writer']['tier'], $panel['technical_writer']['provider']);
        }

        return sprintf('Quorum %s: %s', $panel['quorum'], implode(', ', $reviewers));
    }
}
