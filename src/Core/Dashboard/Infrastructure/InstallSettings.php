<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\ProjectDefault;
use Intakt\Core\Dashboard\Domain\ProjectOverride;
use Intakt\Core\Dashboard\Domain\SettingInForce;
use Intakt\Core\Dashboard\Domain\SettingOrigin;
use Intakt\Core\Dashboard\Domain\SettingsInForce;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubWorkSource\Contract\WorkLabels;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The values come from the compiled container, because those are the ones in force until the cache is cleared, whatever the file says now.
final readonly class InstallSettings
{
    private const string NO_PATHS = 'None listed';

    /**
     * @param list<list<string>>                                $fileKeys
     * @param array<string, float>                              $ceilings
     * @param array<string, mixed>                              $prices
     * @param array<string, array{eligibility_label: string}>   $watched
     * @param array<string, array{tier: string}>                $routing
     * @param array<string, list<string>>                       $protectedPaths
     */
    public function __construct(
        private DashboardHost $host,
        #[Autowire(param: ReviewServices::PROJECT_FILE)]
        private string $projectFile,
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
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $watched,
        #[Autowire(param: BuildServices::ROUTING)]
        private array $routing,
        #[Autowire(param: GitServices::PROTECTED_PATHS)]
        private array $protectedPaths,
    ) {
    }

    public function inForce(): SettingsInForce
    {
        return new SettingsInForce(
            new SettingInForce((string) $this->host->port(), SettingOrigin::Config),
            $this->projectFile,
            $this->ceiling(UsageWindow::FiveHour),
            $this->ceiling(UsageWindow::Weekly),
            $this->fromFile($this->reservePercent.'%', 'github', 'reserve_percent'),
            $this->fromFile($this->conversationsKept(), 'retention', 'conversation_days'),
            $this->fromFile($this->priceList(), 'budget', 'prices'),
            $this->issueLabel(),
            $this->buildTier(),
            $this->protectedFiles(),
        );
    }

    private function ceiling(UsageWindow $window): SettingInForce
    {
        return $this->fromFile($this->ceilings[$window->value].'%', 'budget', 'ceilings', $window->value);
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

    private function priceList(): string
    {
        $models = count($this->prices);
        if (0 === $models) {
            return 'None';
        }

        return sprintf('%d %s, %s', $models, 1 === $models ? 'model' : 'models', null === $this->priceDate ? 'price date unknown' : 'prices of '.$this->priceDate);
    }

    private function issueLabel(): ProjectDefault
    {
        return new ProjectDefault(
            new SettingInForce(WorkLabels::ELIGIBILITY, SettingOrigin::Default),
            $this->overrides(array_map(static fn (array $watch): string => $watch['eligibility_label'], $this->watched), 'watch', 'eligibility_label'),
        );
    }

    private function buildTier(): ProjectDefault
    {
        return new ProjectDefault(
            new SettingInForce(BuildRouting::DEFAULT_TIER->value, SettingOrigin::Default),
            $this->overrides(array_map(static fn (array $project): string => $project['tier'], $this->routing), 'build', 'tier'),
        );
    }

    private function protectedFiles(): ProjectDefault
    {
        return new ProjectDefault(
            new SettingInForce(self::NO_PATHS, SettingOrigin::Default),
            $this->overrides(array_map(static fn (array $paths): string => [] === $paths ? self::NO_PATHS : implode(', ', $paths), $this->protectedPaths), 'protected_paths'),
        );
    }

    /**
     * @param array<array-key, string> $values
     *
     * @return list<ProjectOverride>
     */
    private function overrides(array $values, string ...$keyInProject): array
    {
        $overrides = [];
        foreach ($values as $project => $value) {
            if ($this->fileSets('projects', (string) $project, ...$keyInProject)) {
                $overrides[] = new ProjectOverride((string) $project, $value);
            }
        }

        return $overrides;
    }
}
