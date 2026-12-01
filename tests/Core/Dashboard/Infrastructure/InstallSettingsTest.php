<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use Intakt\Core\BranchCleanup\Infrastructure\BranchCleanupConfiguration;
use Intakt\Core\Budget\Infrastructure\BudgetConfiguration;
use Intakt\Core\Build\Infrastructure\BuildRoutingConfiguration;
use Intakt\Core\Dashboard\Domain\ModelPrice;
use Intakt\Core\Dashboard\Domain\ProjectDefault;
use Intakt\Core\Dashboard\Domain\ProjectOverride;
use Intakt\Core\Dashboard\Domain\SettingInForce;
use Intakt\Core\Dashboard\Domain\SettingOrigin;
use Intakt\Core\Dashboard\Domain\SettingsInForce;
use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\InstallSettings;
use Intakt\Core\Dashboard\Infrastructure\ProjectFileKeys;
use Intakt\Core\Disk\Infrastructure\DiskConfiguration;
use Intakt\Core\Git\Infrastructure\ProtectedPathsConfiguration;
use Intakt\Core\Maintainer\Infrastructure\MaintainerConfiguration;
use Intakt\Core\Review\Infrastructure\RetentionConfiguration;
use Intakt\Core\Review\Infrastructure\ReviewSizeLimitConfiguration;
use Intakt\Core\Watcher\Infrastructure\WatchConfiguration;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubConfiguration;
use Intakt\Plugin\PhpLanguage\Infrastructure\ComposerPolicyConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Each file goes through the module trees as config/packages/ai.php sends it, so a spelling the trees accept is checked against the values they put in force.
#[CoversClass(InstallSettings::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(ProjectFileKeys::class)]
#[UsesClass(ModelPrice::class)]
#[UsesClass(ProjectDefault::class)]
#[UsesClass(ProjectOverride::class)]
#[UsesClass(SettingInForce::class)]
#[UsesClass(SettingOrigin::class)]
#[UsesClass(SettingsInForce::class)]
final class InstallSettingsTest extends TestCase
{
    private const array WATCH = ['repository' => '/fixture', 'base' => 'main', 'task' => 'review'];

    public function testWithAnEmptyProjectFileEveryValueIsTheDefaultAndThePortComesFromConfig(): void
    {
        $settings = $this->settingsOf([]);

        self::assertEquals(new SettingInForce('7781', SettingOrigin::Config), $settings->port);
        self::assertEquals(new SettingInForce('var/data/intakt.yaml', SettingOrigin::Default), $settings->projectFile);
        self::assertEquals(new SettingInForce('90%', SettingOrigin::Default), $settings->fiveHourCeiling);
        self::assertEquals(new SettingInForce('20%', SettingOrigin::Default), $settings->githubReserve);
        self::assertEquals(new SettingInForce('30 days', SettingOrigin::Default), $settings->conversationsKept);
        self::assertEquals(new SettingInForce('None', SettingOrigin::Default), $settings->prices);
        self::assertSame([], $settings->modelPrices);
        self::assertEquals(new SettingInForce('2 GiB', SettingOrigin::Default), $settings->diskFreeSpace);
        self::assertEquals(new SettingInForce('100,000 files', SettingOrigin::Default), $settings->diskFreeFiles);
        self::assertEquals(new SettingInForce('33.33%', SettingOrigin::Default), $settings->urgentShare);
        self::assertEquals(new SettingInForce('symfony, doctrine', SettingOrigin::Default), $settings->trustedVendors);
        self::assertSame(SettingOrigin::Default, $settings->packageTypes->origin);
    }

    public function testAProjectFileThatINTAKTCONFIGNamesSaysSo(): void
    {
        self::assertEquals(new SettingInForce('var/data/intakt.yaml', SettingOrigin::Config), $this->settingsOf([], 'var/data/intakt.yaml')->projectFile);
    }

    public function testAValueTheFileSetsComesFromTheProjectFileEvenWhenItEqualsTheDefault(): void
    {
        $settings = $this->settingsOf(['budget' => ['ceilings' => ['weekly' => 90]], 'github' => ['reserve_percent' => 20]]);

        self::assertEquals(new SettingInForce('90%', SettingOrigin::ProjectFile), $settings->weeklyCeiling);
        self::assertEquals(new SettingInForce('90%', SettingOrigin::Default), $settings->fiveHourCeiling);
        self::assertEquals(new SettingInForce('20%', SettingOrigin::ProjectFile), $settings->githubReserve);
    }

    public function testACeilingWindowKeepsTheDashInItsName(): void
    {
        $settings = $this->settingsOf(['budget' => ['ceilings' => ['five-hour' => 70]]]);

        self::assertEquals(new SettingInForce('70%', SettingOrigin::ProjectFile), $settings->fiveHourCeiling);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, Closure(SettingsInForce): SettingInForce, string}>
     */
    public static function dashedSpellings(): iterable
    {
        yield 'github reserve' => [['github' => ['reserve-percent' => 5]], static fn (SettingsInForce $settings): SettingInForce => $settings->githubReserve, '5%'];
        yield 'conversations kept' => [['retention' => ['conversation-days' => 7]], static fn (SettingsInForce $settings): SettingInForce => $settings->conversationsKept, '7 days'];
        yield 'price date' => [['budget' => ['price-date' => '2026-11-13']], static fn (SettingsInForce $settings): SettingInForce => $settings->prices, 'None'];
        yield 'free disk space' => [['disk' => ['min-free-bytes' => 1024 ** 3]], static fn (SettingsInForce $settings): SettingInForce => $settings->diskFreeSpace, '1 GiB'];
        yield 'free file slots' => [['disk' => ['min-free-inodes' => 5000]], static fn (SettingsInForce $settings): SettingInForce => $settings->diskFreeFiles, '5,000 files'];
        yield 'urgent share' => [['maintainer' => ['urgent-share' => 0.5]], static fn (SettingsInForce $settings): SettingInForce => $settings->urgentShare, '50%'];
        yield 'trusted vendors' => [['composer_policy' => ['trusted-vendors' => ['acme']]], static fn (SettingsInForce $settings): SettingInForce => $settings->trustedVendors, 'acme'];
        yield 'package types' => [['composer_policy' => ['package-types' => ['library']]], static fn (SettingsInForce $settings): SettingInForce => $settings->packageTypes, 'library'];
    }

    /**
     * @param array<string, mixed>                     $file
     * @param Closure(SettingsInForce): SettingInForce $setting
     */
    #[DataProvider('dashedSpellings')]
    public function testADashedKeyTheTreesAcceptComesFromTheProjectFile(array $file, Closure $setting, string $value): void
    {
        self::assertEquals(new SettingInForce($value, SettingOrigin::ProjectFile), $setting($this->settingsOf($file)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, Closure(SettingsInForce): ProjectDefault, string}>
     */
    public static function dashedProjectSpellings(): iterable
    {
        yield 'issue label' => [['watch' => self::WATCH + ['eligibility-label' => 'ready']], static fn (SettingsInForce $settings): ProjectDefault => $settings->issueLabel, 'ready'];
        yield 'strong-tier files' => [['build' => ['sensitive-paths' => ['config/**']]], static fn (SettingsInForce $settings): ProjectDefault => $settings->sensitivePaths, 'config/**'];
        yield 'setbacks that raise the tier' => [['build' => ['escalate-on' => ['stall']]], static fn (SettingsInForce $settings): ProjectDefault => $settings->escalateOn, 'stall'];
        yield 'clean up other branches' => [['clean-other-branches' => true], static fn (SettingsInForce $settings): ProjectDefault => $settings->cleanOtherBranches, 'On'];
        yield 'branches kept' => [['keep-branches' => ['release']], static fn (SettingsInForce $settings): ProjectDefault => $settings->keepBranches, 'release'];
    }

    /**
     * @param array<string, mixed>                     $project
     * @param Closure(SettingsInForce): ProjectDefault $setting
     */
    #[DataProvider('dashedProjectSpellings')]
    public function testADashedKeyInAProjectsSectionIsListedAsItsOverride(array $project, Closure $setting, string $value): void
    {
        self::assertEquals([new ProjectOverride('alpha', $value)], $setting($this->settingsOf(['projects' => ['alpha' => $project]]))->overrides);
    }

    public function testAWatchSectionRenamedWithNameIsListedUnderThatName(): void
    {
        $settings = $this->settingsOf(['projects' => ['original' => ['watch' => self::WATCH + ['name' => 'renamed', 'eligibility_label' => 'ready']]]]);

        self::assertEquals([new ProjectOverride('renamed', 'ready')], $settings->issueLabel->overrides);
    }

    public function testAProjectRenamedWithNameHasItsReviewSizeLimitListedUnderThatName(): void
    {
        $settings = $this->settingsOf(['projects' => ['original' => ['name' => 'renamed', 'review_size_limit' => 350000]]]);

        self::assertEquals([new ProjectOverride('renamed', '350,000 characters')], $settings->reviewSizeLimit->overrides);
        self::assertSame('200,000 characters', $settings->reviewSizeLimit->default->value);
    }

    public function testConversationsKeptForeverSaySo(): void
    {
        $settings = $this->settingsOf(['retention' => ['conversation_days' => 'forever']]);

        self::assertEquals(new SettingInForce('Forever', SettingOrigin::ProjectFile), $settings->conversationsKept);
    }

    public function testOneDayOfConversationsIsSingular(): void
    {
        self::assertSame('1 day', $this->settingsOf(['retention' => ['conversation_days' => 1]])->conversationsKept->value);
    }

    public function testThePricesNameHowManyModelsTheirDayAndEachModelsRates(): void
    {
        $settings = $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => 1, 'output' => 5], 'n' => ['input' => 2.5, 'output' => 10]], 'price_date' => '2026-11-13']]);

        self::assertEquals(new SettingInForce('2 models, prices of 2026-11-13', SettingOrigin::ProjectFile), $settings->prices);
        self::assertEquals([
            new ModelPrice('m', '$1 input, $5 output per million tokens'),
            new ModelPrice('n', '$2.5 input, $10 output per million tokens'),
        ], $settings->modelPrices);
    }

    public function testAChangedRateChangesThePage(): void
    {
        $at = fn (float $input): array => $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => $input, 'output' => 3]]]])->modelPrices;

        self::assertNotEquals($at(1.0), $at(9.0));
    }

    public function testPricesWithoutADaySayTheDayIsUnknown(): void
    {
        self::assertSame('1 model, price date unknown', $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => 1, 'output' => 1]]]])->prices->value);
    }

    public function testAProjectThatSetsItsOwnIssueLabelIsListedAndOneOnTheDefaultIsNot(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['watch' => self::WATCH + ['eligibility_label' => 'ready']], 'beta' => ['watch' => self::WATCH]]]);

        self::assertEquals(new SettingInForce('intakt', SettingOrigin::Default), $settings->issueLabel->default);
        self::assertEquals([new ProjectOverride('alpha', 'ready')], $settings->issueLabel->overrides);
    }

    public function testAProjectsBuildRulesAreListed(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['build' => ['tier' => 'strong', 'escalate_on' => []]], 'beta' => []]]);

        self::assertSame('standard', $settings->buildTier->default->value);
        self::assertEquals([new ProjectOverride('alpha', 'strong')], $settings->buildTier->overrides);
        self::assertSame('failed-attempt, blocking-finding, stall', $settings->escalateOn->default->value);
        self::assertEquals([new ProjectOverride('alpha', 'Never')], $settings->escalateOn->overrides);
        self::assertSame([], $settings->sensitivePaths->overrides);
    }

    public function testAProjectsProtectedFilesAreListedAndAnEmptyListSaysNoneListed(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['protected_paths' => ['bin/check', '.github']], 'beta' => ['protected_paths' => []]]]);

        self::assertEquals([new ProjectOverride('alpha', 'bin/check, .github'), new ProjectOverride('beta', 'None listed')], $settings->protectedFiles->overrides);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function settingsOf(array $file, ?string $variable = null): SettingsInForce
    {
        $projects = $file['projects'] ?? [];
        self::assertIsArray($projects);
        $sections = $this->sectionsOf($projects);
        /** @var array{ceilings: array<string, float>, prices: array<string, array{input: float, output: float}>, price_date: string|null} $budget */
        $budget = $this->processed(new BudgetConfiguration(), $file, 'budget');
        /** @var array{min_free_bytes: int, min_free_inodes: int} $disk */
        $disk = $this->processed(new DiskConfiguration(), $file, 'disk');
        /** @var array{trusted_vendors: list<string>, package_types: list<string>} $policy */
        $policy = $this->processed(new ComposerPolicyConfiguration(), $file, 'composer_policy');
        /** @var array{conversation_days: int|string} $retention */
        $retention = $this->processed(new RetentionConfiguration(), $file, 'retention');
        /** @var array{reserve_percent: int} $github */
        $github = $this->processed(new GitHubConfiguration(), $file, 'github');
        /** @var array{urgent_share: float} $maintainer */
        $maintainer = $this->processed(new MaintainerConfiguration(), $file, 'maintainer');
        /** @var array<string, array{eligibility_label: string}> $watched */
        $watched = $this->processedProjects(new WatchConfiguration(), $sections['watch']);
        /** @var array<string, array{build: array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}}> $routing */
        $routing = $this->processedProjects(new BuildRoutingConfiguration(), $sections['build']);
        /** @var array<string, array{protected_paths: list<string>}> $protected */
        $protected = $this->processedProjects(new ProtectedPathsConfiguration(), $sections['protected']);
        /** @var array<string, array{clean_other_branches: bool, keep_branches: list<string>}> $cleanups */
        $cleanups = $this->processedProjects(new BranchCleanupConfiguration(), array_filter($sections['cleanup']));

        return new InstallSettings(
            new DashboardHost(7781),
            'var/data/intakt.yaml',
            $variable,
            ProjectFileKeys::of($file),
            $budget['ceilings'],
            $budget['prices'],
            $budget['price_date'],
            $github['reserve_percent'],
            RetentionConfiguration::daysOf($retention['conversation_days']),
            $disk['min_free_bytes'],
            $disk['min_free_inodes'],
            $maintainer['urgent_share'],
            $policy['trusted_vendors'],
            $policy['package_types'],
            $watched,
            array_map(static fn (array $project): array => $project['build'], $routing),
            array_map(static fn (array $project): array => $project['protected_paths'], $protected),
            ReviewSizeLimitConfiguration::limitsOf($sections['names'], $sections['size']),
            $cleanups,
        )->inForce();
    }

    // Split as config/packages/ai.php splits it, because each module's tree refuses the keys of the others.
    /**
     * @param array<array-key, mixed> $projects
     *
     * @return array{watch: array<array-key, mixed>, build: array<array-key, mixed>, protected: array<array-key, mixed>, cleanup: array<array-key, array<array-key, mixed>>, size: array<array-key, mixed>, names: list<int|string>}
     */
    private function sectionsOf(array $projects): array
    {
        $sections = ['watch' => [], 'build' => [], 'protected' => [], 'cleanup' => [], 'size' => [], 'names' => []];
        foreach ($projects as $name => $project) {
            self::assertIsArray($project);
            $key = ReviewSizeLimitConfiguration::keyOf($name, $project['name'] ?? null);
            $sections['names'][] = $key;
            $sections['watch'] += array_key_exists('watch', $project) ? [$name => $project['watch']] : [];
            $sections['build'][$name] = array_intersect_key($project, ['build' => true]);
            $sections['protected'] += array_key_exists('protected_paths', $project) ? [$name => ['protected_paths' => $project['protected_paths']]] : [];
            $sections['cleanup'][$name] = array_intersect_key($project, array_flip(['clean_other_branches', 'clean-other-branches', 'keep_branches', 'keep-branches']));
            $sections['size'] += array_key_exists(ReviewSizeLimitConfiguration::KEY, $project) ? [$key => $project[ReviewSizeLimitConfiguration::KEY]] : [];
        }

        return $sections;
    }

    /**
     * @param array<string, mixed> $file
     *
     * @return array<array-key, mixed>
     */
    private function processed(ConfigurationInterface $tree, array $file, string $key): array
    {
        $section = array_key_exists($key, $file) ? [$key => $file[$key]] : [];

        $processed = new Processor()->processConfiguration($tree, [$section])[$key];
        self::assertIsArray($processed);

        return $processed;
    }

    /**
     * @param array<array-key, mixed> $projects
     *
     * @return array<array-key, mixed>
     */
    private function processedProjects(ConfigurationInterface $tree, array $projects): array
    {
        $processed = new Processor()->processConfiguration($tree, [['projects' => $projects]])['projects'] ?? [];
        self::assertIsArray($processed);

        return $processed;
    }
}
