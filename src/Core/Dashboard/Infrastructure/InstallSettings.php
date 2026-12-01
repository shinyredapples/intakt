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
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ReviewerForLoopServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubWorkSource\Contract\WorkLabels;
use Intakt\Plugin\PhpLanguage\Contract\PhpLanguageServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// From the compiled container, since its values are in force until the cache is cleared; every text is redacted, since a key may hold a credential by mistake.
/**
 * @phpstan-type Rates array{input: float, output: float, cache_read: float, cache_write: float}
 * @phpstan-type Watch array{repository: string, base: string, task: string, github?: string, eligibility_label: string}
 * @phpstan-type Routing array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}
 * @phpstan-type Cleanup array{clean_other_branches: bool, keep_branches: list<string>}
 * @phpstan-type Tiers array{tiers: array<string, array{provider: string, model: string, max_output: int, substitutes: list<array{provider: string, model: string}>}>}
 * @phpstan-type Member array{tier: string, provider: string, prompt: string, budget: int}
 * @phpstan-type Reviewer array{role: string, tier: string, provider: string, prompt: string, budget: int}
 * @phpstan-type Panel array{quorum: string, reviewers: list<Reviewer>, rules: list<array{min_lines?: int, paths: list<string>, reviewers: list<Reviewer>}>, technical_writer?: array{tier: string, provider: string, prompt: string, budget: int, paths: list<string>}}
 */
final readonly class InstallSettings
{
    private const string NO_PATHS = 'None listed';
    private const string NOT_SET = 'Not set';
    public const string HIDDEN_TASK = 'hidden, since it holds an address with a possible sign-in; read it in the project file';

    /**
     * @param list<list<string>>                        $fileKeys
     * @param array<string, float>                      $ceilings
     * @param array<array-key, Rates>                   $prices
     * @param list<string>                              $trustedVendors
     * @param list<string>                              $packageTypes
     * @param array<array-key, Watch>                   $watched
     * @param array<array-key, Routing>                 $routing
     * @param array<array-key, list<string>>            $protectedPaths
     * @param array<array-key, int>                     $sizeLimits
     * @param array<array-key, Cleanup>                 $branchCleanups
     * @param array<string, list<string>>               $accounts
     * @param array{model: string, effort: string}|null $codex
     * @param array<array-key, Tiers>                   $tierProjects
     * @param array<array-key, Panel>                   $panels
     * @param array<array-key, string>                  $jobImages
     * @param array<array-key, string>                  $modes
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
        private Redactor $redactor,
    ) {
    }

    public function inForce(): SettingsInForce
    {
        return new SettingsInForce(
            $this->setting((string) $this->host->port(), SettingOrigin::Config),
            $this->setting($this->shown($this->projectFile), null === $this->projectFileVariable ? SettingOrigin::Default : SettingOrigin::Config),
            $this->ceiling(UsageWindow::FiveHour),
            $this->ceiling(UsageWindow::Weekly),
            $this->fromFile($this->reservePercent.'%', 'github', 'reserve_percent'),
            $this->fromFile($this->conversationsKept(), 'retention', 'conversation_days'),
            $this->priceList(),
            $this->modelPrices(),
            $this->fromFile($this->bytes($this->minFreeBytes), 'disk', 'min_free_bytes'),
            $this->fromFile(number_format($this->minFreeInodes).' files', 'disk', 'min_free_inodes'),
            $this->fromFile($this->exact($this->urgentShare, 2).'%', 'maintainer', 'urgent_share'),
            $this->fromFile($this->listed($this->trustedVendors), 'composer_policy', 'trusted_vendors'),
            $this->fromFile($this->listed($this->packageTypes), 'composer_policy', 'package_types'),
            $this->fromFile($this->accountList(), 'accounts'),
            $this->fromFile(null === $this->codex ? self::NOT_SET : sprintf('%s, %s effort', $this->shown($this->codex['model']), $this->codex['effort']), Provider::Codex->configKey()),
            $this->perProject(WorkLabels::ELIGIBILITY, array_map(fn (array $watch): string => $this->shown($watch['eligibility_label']), $this->watched), 'watch', 'eligibility_label'),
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
            $this->perProject(self::NOT_SET, array_map($this->image(...), $this->jobImages), 'review_job'),
            $this->perProject(ProjectMode::Live->value, $this->modes, 'mode'),
        );
    }

    private function setting(string $value, SettingOrigin $origin): SettingInForce
    {
        return new SettingInForce($value, $origin);
    }

    // Whole or not at all, since no pattern can tell where a credential in free text ends.
    private function shown(string $text, string $hidden = Redaction::MARKER): string
    {
        return SignIn::mayBeIn($text) ? $hidden : $this->redactor->redact($text);
    }

    private function ceiling(UsageWindow $window): SettingInForce
    {
        return $this->fromFile($this->exact($this->ceilings[$window->value]).'%', 'budget', 'ceilings', $window->value);
    }

    private function fromFile(string $value, string ...$key): SettingInForce
    {
        return $this->setting($value, $this->fileSets(...$key) ? SettingOrigin::ProjectFile : SettingOrigin::Default);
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
        $value = match (true) {
            0 !== $models => sprintf('%d %s, %s', $models, 1 === $models ? 'model' : 'models', null === $this->priceDate ? 'price date unknown' : 'prices of '.$this->shown($this->priceDate)),
            null === $this->priceDate => 'None',
            default => 'None, price date '.$this->shown($this->priceDate),
        };

        return $this->setting($value, $this->fileSets('budget', 'prices') || $this->fileSets('budget', 'price_date') ? SettingOrigin::ProjectFile : SettingOrigin::Default);
    }

    /**
     * @return list<ModelPrice>
     */
    private function modelPrices(): array
    {
        $prices = [];
        foreach ($this->prices as $model => $rates) {
            // Cast, since PHP turns a numeric model name into an integer key.
            $prices[] = new ModelPrice($this->shown((string) $model), sprintf('$%s input, $%s output, $%s cache read, $%s cache write per million tokens', $this->exact($rates['input']), $this->exact($rates['output']), $this->exact($rates['cache_read']), $this->exact($rates['cache_write'])));
        }

        return $prices;
    }

    // In the largest unit that divides it, so nothing is rounded.
    private function bytes(int $bytes): string
    {
        foreach (['GiB' => 1024 ** 3, 'MiB' => 1024 ** 2, 'KiB' => 1024] as $unit => $size) {
            if (0 === $bytes % $size) {
                return number_format(intdiv($bytes, $size)).' '.$unit;
            }
        }

        return number_format($bytes).' bytes';
    }

    // The shortest form that reads back as the same number, its point moved by the exponent (and by two places for a share); abs(), because -0.0 reads -0.
    private function exact(float $number, int $places = 0): string
    {
        [$mantissa, $exponent] = explode('E', var_export(abs($number), true)) + [1 => '0'];
        [$whole, $decimals] = explode('.', $mantissa) + [1 => ''];
        $point = strlen($whole) + (int) $exponent + $places;
        $digits = str_pad(str_repeat('0', max(0, 1 - $point)).$whole.$decimals, $point, '0');
        $ones = max(0, $point - 1);

        return rtrim(rtrim(ltrim(substr($digits, 0, $ones), '0').$digits[$ones].'.'.substr($digits, $ones + 1), '0'), '.');
    }

    /**
     * @param list<string> $entries
     */
    private function listed(array $entries, string $none = self::NO_PATHS): string
    {
        return [] === $entries ? $none : implode(', ', array_map($this->shown(...), $entries));
    }

    // Names and providers only, so no credential reaches the page, even masked.
    private function accountList(): string
    {
        $listed = [];
        foreach ($this->accounts as $provider => $names) {
            $note = match (true) {
                $this->fileSets('accounts', $provider) => '',
                // No word on its login file, because listing the account does not check it.
                [] === [...Provider::from($provider)->variables()] => ' (default account)',
                default => ' (default account, its key is set)',
            };
            $listed[] = $provider.': '.$this->listed($names).$note;
        }

        return [] === $listed ? 'None' : implode('; ', $listed);
    }

    /**
     * @param array<array-key, string> $values
     */
    private function perProject(string $default, array $values, string ...$keyInProject): ProjectDefault
    {
        $overrides = [];
        foreach ($values as $project => $value) {
            if ($this->fileSets('projects', (string) $project, ...$keyInProject)) {
                $overrides[] = new ProjectOverride($this->shown((string) $project), $value);
            }
        }

        return new ProjectDefault(new SettingInForce($default, SettingOrigin::Default), $overrides);
    }

    private function characters(int $count): string
    {
        return number_format($count).' characters';
    }

    /**
     * @param Watch $watch
     */
    private function watchedAt(array $watch): string
    {
        return sprintf('%s, base %s%s, task: %s', $this->address($this->redactor->redact($watch['repository'])), $this->shown($watch['base']), isset($watch['github']) ? ', GitHub '.$this->shown($watch['github']) : '', $this->shown($watch['task'], self::HIDDEN_TASK));
    }

    // Hides a query or fragment, and all before the last @ but the scheme or a plain git@, percent-encoded too, since each may hold a credential; all of it when an @ follows the first ? or #, as both may be in a password.
    private function address(string $address): string
    {
        if (0 !== preg_match('~(?:[?#]|%(?:25)*(?:3f|23)).*(?:@|%(?:25)*40)~is', $address)) {
            return Redaction::MARKER;
        }

        return preg_replace(['~([?#]|%(?:25)*(?:3f|23)).*~is', '~^(\s*+(?:[a-z][a-z0-9+.-]*://)?+)(?!git@[^@%]*\z).*(@|%(?:25)*40)~is'], ['$1'.Redaction::MARKER, '$1'.Redaction::MARKER.'$2'], $address) ?? Redaction::MARKER;
    }

    /**
     * @param Tiers $project
     */
    private function tierList(array $project): string
    {
        $tiers = [];

        foreach ($project['tiers'] as $tier => $mapping) {
            $substitutes = array_map(fn (array $substitute): string => $substitute['provider'].' '.$this->shown($substitute['model']), $mapping['substitutes']);
            $tiers[] = sprintf('%s: %s %s, up to %s output tokens', $tier, $mapping['provider'], $this->shown($mapping['model']), number_format($mapping['max_output'])).([] === $substitutes ? '' : ', then '.implode(', then ', $substitutes));
        }

        return implode('; ', $tiers);
    }

    /**
     * @param Panel $panel
     */
    private function panel(array $panel): string
    {
        $parts = [sprintf('Quorum %s', $panel['quorum']), $this->reviewers($panel['reviewers'])];

        foreach ($panel['rules'] as $rule) {
            $triggers = isset($rule['min_lines']) ? [sprintf('from %d changed lines', $rule['min_lines'])] : [];

            if ([] !== $rule['paths']) {
                $triggers[] = 'on '.$this->listed($rule['paths']);
            }

            $parts[] = sprintf('%s: %s', implode(' or ', $triggers), $this->reviewers($rule['reviewers']));
        }

        if (isset($panel['technical_writer'])) {
            $writer = $panel['technical_writer'];
            $parts[] = sprintf('on %s: %s', $this->listed($writer['paths']), $this->member('technical writer', $writer));
        }

        return implode('; ', $parts);
    }

    // Judged without its digest, because only there an @ is part of an image's name; hidden when the pattern fails.
    private function image(string $image): string
    {
        $name = preg_replace('~@sha256:[0-9a-f]{64}\z~', '', $image);

        return null === $name || SignIn::mayBeIn($name) ? Redaction::MARKER : $this->redactor->redact($image);
    }

    /**
     * @param list<Reviewer> $reviewers
     */
    private function reviewers(array $reviewers): string
    {
        return implode(', ', array_map(fn (array $reviewer): string => $this->member($reviewer['role'], $reviewer), $reviewers));
    }

    /**
     * @param Member $member
     */
    private function member(string $role, array $member): string
    {
        return sprintf('%s (%s, %s, budget %d, "%s")', $this->shown($role), $member['tier'], $member['provider'], $member['budget'], $this->shown($member['prompt']));
    }
}
