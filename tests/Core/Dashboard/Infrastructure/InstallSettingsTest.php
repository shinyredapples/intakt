<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\ProjectsConfiguration;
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
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Infrastructure\PanelConfiguration;
use Intakt\Core\Review\Infrastructure\RetentionConfiguration;
use Intakt\Core\Review\Infrastructure\ReviewJobConfiguration;
use Intakt\Core\Review\Infrastructure\ReviewSizeLimitConfiguration;
use Intakt\Core\ReviewerForLoop\Infrastructure\ProjectModeConfiguration;
use Intakt\Core\Watcher\Infrastructure\WatchConfiguration;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubConfiguration;
use Intakt\Plugin\PhpLanguage\Infrastructure\ComposerPolicyConfiguration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Through the module trees as config/packages/ai.php sends it, so values match those in force.
/**
 * @phpstan-import-type Cleanup from InstallSettings
 * @phpstan-import-type Panel from InstallSettings
 * @phpstan-import-type Rates from InstallSettings
 * @phpstan-import-type Routing from InstallSettings
 * @phpstan-import-type Tiers from InstallSettings
 * @phpstan-import-type Watch from InstallSettings
 */
#[CoversClass(InstallSettings::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(ProjectFileKeys::class)]
#[UsesClass(ModelPrice::class)]
#[UsesClass(ProjectDefault::class)]
#[UsesClass(ProjectOverride::class)]
#[UsesClass(SettingInForce::class)]
#[UsesClass(SettingOrigin::class)]
#[UsesClass(SettingsInForce::class)]
#[UsesClass(ProjectsConfiguration::class)]
#[UsesClass(PanelConfiguration::class)]
#[UsesClass(ReviewJobConfiguration::class)]
#[UsesClass(ProjectModeConfiguration::class)]
#[UsesClass(WatchConfiguration::class)]
final class InstallSettingsTest extends TestCase
{
    private const array WATCH = ['repository' => '/fixture', 'base' => 'main', 'task' => 'review'];
    private const array TIERS = [
        'light' => ['provider' => 'anthropic', 'model' => 'f'],
        'standard' => ['provider' => 'anthropic', 'model' => 's'],
        'strong' => ['provider' => 'anthropic', 'model' => 'g', 'substitutes' => [['provider' => 'openai', 'model' => 'o']]],
    ];
    private const string SECRET = 'fixture_credential';

    /**
     * @var list<string>
     */
    private array $keyedProviders = [];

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
        self::assertSame('Not set', $settings->tiers->default->value);
        self::assertSame('live', $settings->mode->default->value);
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
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function dashedSpellings(): iterable
    {
        yield 'github reserve' => [['github' => ['reserve-percent' => 5]], 'githubReserve', '5%'];
        yield 'conversations kept' => [['retention' => ['conversation-days' => 7]], 'conversationsKept', '7 days'];
        yield 'price date' => [['budget' => ['price-date' => '2026-11-13']], 'prices', 'None'];
        yield 'free disk space' => [['disk' => ['min-free-bytes' => 1024 ** 3]], 'diskFreeSpace', '1 GiB'];
        yield 'free file slots' => [['disk' => ['min-free-inodes' => 5000]], 'diskFreeFiles', '5,000 files'];
        yield 'urgent share' => [['maintainer' => ['urgent-share' => 0.5]], 'urgentShare', '50%'];
        yield 'trusted vendors' => [['composer_policy' => ['trusted-vendors' => ['acme']]], 'trustedVendors', 'acme'];
        yield 'package types' => [['composer_policy' => ['package-types' => ['library']]], 'packageTypes', 'library'];
    }

    /**
     * @param array<string, mixed> $file
     */
    #[DataProvider('dashedSpellings')]
    public function testADashedKeyTheTreesAcceptComesFromTheProjectFile(array $file, string $row, string $value): void
    {
        self::assertEquals(new SettingInForce($value, SettingOrigin::ProjectFile), get_object_vars($this->settingsOf($file))[$row]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function dashedProjectSpellings(): iterable
    {
        yield 'issue label' => [['watch' => self::WATCH + ['eligibility-label' => 'ready']], 'issueLabel', 'ready'];
        yield 'strong-tier files' => [['build' => ['sensitive-paths' => ['config/**']]], 'sensitivePaths', 'config/**'];
        yield 'setbacks that raise the tier' => [['build' => ['escalate-on' => ['stall']]], 'escalateOn', 'stall'];
        yield 'clean up other branches' => [['clean-other-branches' => true], 'cleanOtherBranches', 'On'];
        yield 'branches kept' => [['keep-branches' => ['release']], 'keepBranches', 'release'];
    }

    /**
     * @param array<string, mixed> $project
     */
    #[DataProvider('dashedProjectSpellings')]
    public function testADashedKeyInAProjectsSectionIsListedAsItsOverride(array $project, string $row, string $value): void
    {
        $this->assertOverride($value, $project, $row);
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
            new ModelPrice('m', '$1 input, $5 output, $1 cache read, $1 cache write per million tokens'),
            new ModelPrice('n', '$2.5 input, $10 output, $2.5 cache read, $2.5 cache write per million tokens'),
        ], $settings->modelPrices);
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

    public function testEveryRateOfANumericModelNameIsShown(): void
    {
        $settings = $this->settingsOf(['budget' => ['prices' => ['42' => ['input' => 0.004, 'output' => 0.016, 'cache_read' => 0.0004, 'cache_write' => 0.005]]]]);

        self::assertEquals([new ModelPrice('42', '$0.004 input, $0.016 output, $0.0004 cache read, $0.005 cache write per million tokens')], $settings->modelPrices);
    }

    /**
     * @return iterable<array{float, string}>
     */
    public static function rates(): iterable
    {
        yield [1.2345678901234567, '1.2345678901234567'];
        yield [0.30000000000000004, '0.30000000000000004'];
        yield [1e30, '1'.str_repeat('0', 30)];
        yield [1.5e15, '1500000000000000'];
        yield [1e-16, '0.0000000000000001'];
        yield [2.5e-7, '0.00000025'];
        yield [0.004, '0.004'];
        yield [0.0, '0'];
        yield [-0.0, '0'];
    }

    #[DataProvider('rates')]
    public function testARateKeepsAllItsDigits(float $rate, string $shown): void
    {
        $settings = $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => $rate, 'output' => 1]]]]);

        self::assertStringStartsWith('$'.$shown.' input,', $settings->modelPrices[0]->rates);
    }

    public function testACeilingIsNotRounded(): void
    {
        self::assertSame('99.999%', $this->settingsOf(['budget' => ['ceilings' => ['weekly' => 99.999]]])->weeklyCeiling->value);
    }

    public function testAProjectListWithNamedEntriesListsTheSizeLimitUnderTheName(): void
    {
        $settings = $this->settingsOf(['projects' => [['name' => 'alpha', 'review_size_limit' => 350000]]]);

        self::assertEquals([new ProjectOverride('alpha', '350,000 characters')], $settings->reviewSizeLimit->overrides);
    }

    public function testAProjectListWithNamedEntriesListsTheWatchSectionUnderItsName(): void
    {
        $settings = $this->settingsOf(['projects' => [['name' => 'alpha', 'watch' => self::WATCH + ['name' => 'alpha', 'eligibility_label' => 'ready']]]]);

        self::assertEquals([new ProjectOverride('alpha', 'ready')], $settings->issueLabel->overrides);
    }

    public function testARenamedProjectsBuildTierStaysUnderTheKeyTheBuildTreeReads(): void
    {
        $settings = $this->settingsOf(['projects' => ['original' => ['name' => 'renamed', 'build' => ['tier' => 'strong']]]]);

        self::assertEquals([new ProjectOverride('original', 'strong')], $settings->buildTier->overrides);
    }

    public function testTheAccountsShowNamesAndProvidersOnly(): void
    {
        $settings = $this->settingsOf(['accounts' => ['claude_code' => ['main', 'spare'], 'codex' => ['team']]]);

        self::assertEquals(new SettingInForce('claude_code: main, spare; codex: team', SettingOrigin::ProjectFile), $settings->accounts);
    }

    public function testAnAccountTheFileDoesNotListIsShownAsADefault(): void
    {
        $this->keyedProviders = ['anthropic'];
        $settings = $this->settingsOf(['accounts' => ['openai-compatible' => ['default']]]);

        self::assertEquals(new SettingInForce('openai_compatible: default; anthropic: default (default account, its key is set)', SettingOrigin::ProjectFile), $settings->accounts);
    }

    public function testWithoutAccountsListedTheAccountsSayNone(): void
    {
        self::assertEquals(new SettingInForce('None', SettingOrigin::Default), $this->settingsOf([])->accounts);
    }

    public function testTheCodexModelAndEffortAreShown(): void
    {
        self::assertEquals(new SettingInForce('Not set', SettingOrigin::Default), $this->settingsOf([])->codex);
        self::assertEquals(new SettingInForce('gpt-5, high effort', SettingOrigin::ProjectFile), $this->settingsOf(['codex' => ['model' => 'gpt-5', 'effort' => 'high']])->codex);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function aiWiring(): iterable
    {
        yield 'tiers' => [['tiers' => self::TIERS], 'tiers', 'light: anthropic f, up to 4,000 output tokens; standard: anthropic s, up to 8,000 output tokens; strong: anthropic g, up to 16,000 output tokens, then openai o'];
        yield 'review job' => [['review_job' => ['image' => 'php:8.5']], 'reviewJob', 'php:8.5'];
        yield 'mode' => [['mode' => 'reviewer-for-loop'], 'mode', 'reviewer-for-loop'];
        yield 'review job digest' => [['review_job' => ['image' => 'r:5000/i@sha256:d']], 'reviewJob', 'r:5000/i@sha256:d'];
        yield 'watched repository' => [['watch' => self::WATCH + ['github' => 'acme/alpha']], 'watchedRepository', '/fixture, base main, GitHub acme/alpha, task: review'];
    }

    /**
     * @param array<string, mixed> $project
     */
    #[DataProvider('aiWiring')]
    public function testAProjectsAiWiringIsListed(array $project, string $row, string $value): void
    {
        $this->assertOverride($value, $project, $row);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'query' => ['https://h/a.git?access_token=v', 'https://h/a.git?[redacted]'];
        yield 'leading space' => [' https://h/a.git?access_token=v', ' https://h/a.git?[redacted]'];
        yield 'scp form' => ['git@h:a.git?v', 'git@h:a.git?[redacted]'];
        yield 'fragment' => ["https://h/a.git#v\nv", 'https://h/a.git#[redacted]'];
        yield 'upper case, two @' => ['HTTPS://u:v@v@h/a ', 'HTTPS://[redacted]@h/a '];
        yield 'slash' => ['https://u:v/v@h/a', 'https://[redacted]@h/a'];
        yield 'space' => ['https://u:v v@h/a', 'https://[redacted]@h/a'];
        yield 'scp password' => ['u:v@h:a', '[redacted]@h:a'];
        yield 'git as the host' => ['git@h:v@h:a', '[redacted]@h:a'];
        yield 'ssh' => ['ssh://u:v@h/a', 'ssh://[redacted]@h/a'];
        yield 'transport' => ['x::https://u:v@h/a', '[redacted]@h/a'];
        yield 'encoded query' => ['https://h/a%3Fv', 'https://h/a%3F[redacted]'];
        yield 'encoded address' => ['https%3A%2F%2Fu%3Av%2540h', '[redacted]%2540h'];
        yield 'query or password' => ['https://u:v?v@h', '[redacted]'];
    }

    #[DataProvider('addresses')]
    public function testNoCredentialInAnAddressIsShown(string $address, string $shown): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['watch' => ['repository' => $address] + self::WATCH]]]);

        self::assertSame($shown.', base main, task: review', $settings->watchedRepository->overrides[0]->value);
    }

    public function testAnAddressInAnyTextIsMaskedToo(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['build' => ['sensitive_paths' => ['https://h/a?v', 'u:v@h/a', 'u%3Av%40h/a']], 'review_job' => ['image' => 'u:v@r/i']]]]);

        self::assertSame('https://h/a?[redacted], [redacted]@h/a, [redacted]%40h/a', $settings->sensitivePaths->overrides[0]->value);
        self::assertSame('[redacted]@r/i', $settings->reviewJob->overrides[0]->value);
    }

    public function testAPanelsRulesAndItsTechnicalWriterAreListedWithWhatTriggersThem(): void
    {
        $code = ['role' => 'code', 'tier' => 'strong', 'provider' => 'anthropic', 'prompt' => 'Review.', 'budget' => 10];
        $review = ['quorum' => 'majority', 'reviewers' => [$code], 'rules' => [['min_lines' => 400, 'paths' => ['config/**'], 'reviewers' => [['role' => 'security'] + $code]]], 'technical_writer' => array_diff_key($code, ['role' => true]) + ['paths' => ['docs/**']]];
        $settings = $this->settingsOf(['projects' => ['alpha' => ['tiers' => self::TIERS, 'review' => $review]]]);

        self::assertSame('Quorum majority; code (strong, anthropic, budget 10, "Review."); from 400 changed lines or on config/**: security (strong, anthropic, budget 10, "Review."); on docs/**: technical writer (strong, anthropic, budget 10, "Review.")', $settings->reviewPanel->overrides[0]->value);
    }

    // Every text a project file can hold carries the marker, so a row that shows a text unredacted fails here.
    public function testNoTextOfTheProjectFileReachesThePageUnredacted(): void
    {
        $member = ['tier' => 'strong', 'provider' => 'anthropic', 'prompt' => self::SECRET, 'budget' => 1];
        $reviewer = ['role' => self::SECRET] + $member;
        $tier = ['provider' => 'anthropic', 'model' => self::SECRET, 'substitutes' => [['provider' => 'openai', 'model' => self::SECRET]]];
        $settings = $this->settingsOf([
            'accounts' => ['claude_code' => [self::SECRET]],
            'codex' => ['model' => self::SECRET, 'effort' => 'high'],
            'budget' => ['prices' => [self::SECRET => ['input' => 1, 'output' => 2]]],
            'composer_policy' => ['trusted_vendors' => [self::SECRET], 'package_types' => [self::SECRET]],
            'projects' => [self::SECRET => [
                'watch' => ['repository' => 'https://user:'.self::SECRET.'@example.com/acme.git', 'base' => self::SECRET, 'task' => self::SECRET, 'github' => 'acme/'.self::SECRET, 'eligibility_label' => self::SECRET],
                'build' => ['sensitive_paths' => [self::SECRET]],
                'protected_paths' => [self::SECRET],
                'keep_branches' => [self::SECRET],
                'tiers' => array_fill_keys(['strong', 'standard', 'light'], $tier),
                'review' => ['quorum' => 'all', 'reviewers' => [$reviewer], 'rules' => [['paths' => [self::SECRET], 'reviewers' => [$reviewer]]], 'technical_writer' => $member + ['paths' => [self::SECRET]]],
                'review_job' => ['image' => 'registry.example.com/'.self::SECRET],
            ]],
        ], null, 'var/'.self::SECRET.'.yaml');
        $shown = json_encode($settings, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString(self::SECRET, $shown);
        $redacted = array_filter(get_object_vars($settings), static fn (mixed $row): bool => str_contains(json_encode($row, JSON_THROW_ON_ERROR), '[redacted]'));
        self::assertSame(['projectFile', 'modelPrices', 'trustedVendors', 'packageTypes', 'accounts', 'codex', 'issueLabel', 'sensitivePaths', 'protectedFiles', 'keepBranches', 'watchedRepository', 'tiers', 'reviewPanel', 'reviewJob'], array_keys($redacted));
    }

    /**
     * @param array<string, mixed> $project
     */
    private function assertOverride(string $value, array $project, string $row): void
    {
        $setting = get_object_vars($this->settingsOf(['projects' => ['alpha' => $project]]))[$row];
        self::assertInstanceOf(ProjectDefault::class, $setting);
        self::assertEquals([new ProjectOverride('alpha', $value)], $setting->overrides);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function settingsOf(array $file, ?string $variable = null, string $path = 'var/data/intakt.yaml'): SettingsInForce
    {
        $projects = $file['projects'] ?? [];
        self::assertIsArray($projects);
        $sections = $this->sectionsOf($projects);
        /** @var array{ceilings: array<string, float>, prices: array<string, Rates>, price_date: string|null} $budget */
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
        /** @var array<string, Watch> $watched */
        $watched = $this->processedProjects(new WatchConfiguration(), $sections['watch']);
        /** @var array<string, array{build: Routing}> $routing */
        // For every project, since config/packages/ai.php does so.
        $routing = $this->processedProjects(new BuildRoutingConfiguration(), array_replace(array_fill_keys($sections['names'], []), $sections['build']));
        /** @var array<string, array{protected_paths: list<string>}> $protected */
        $protected = $this->processedProjects(new ProtectedPathsConfiguration(), $sections['protected']);
        /** @var array<string, Cleanup> $cleanups */
        $cleanups = $this->processedProjects(new BranchCleanupConfiguration(), array_filter($sections['cleanup']));
        $ai = $this->aiOf($file, $sections['tiers']);
        $tierProviders = array_map(static fn (array $project): array => array_map(static fn (array $tier): string => $tier['provider'], $project['tiers']), $ai['projects']);
        /** @var array<string, Panel> $panels */
        $panels = $this->processedProjects(new PanelConfiguration($tierProviders), $sections['review']);
        /** @var array<string, array{image: string}> $jobs */
        $jobs = $this->processedProjects(new ReviewJobConfiguration(), $sections['review_job']);
        /** @var array<string, array{mode: string}> $modes */
        $modes = $this->processedProjects(new ProjectModeConfiguration(), $sections['mode']);

        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace(self::SECRET, '[redacted]', $text));

        return new InstallSettings(
            new DashboardHost(7781),
            $path,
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
            $ai['listed'],
            $ai['codex'] ?? null,
            $ai['projects'],
            $panels,
            ReviewJobConfiguration::imagesOf($jobs),
            array_map(static fn (array $project): string => $project['mode'], $modes),
            $redactor,
        )->inForce();
    }

    // Split as config/packages/ai.php splits it, because each module's tree refuses the keys of the others.
    /**
     * @param array<array-key, mixed> $projects
     *
     * @return array{watch: array<array-key, mixed>, build: array<array-key, mixed>, protected: array<array-key, mixed>, cleanup: array<array-key, array<array-key, mixed>>, size: array<array-key, mixed>, names: list<int|string>, tiers: array<array-key, mixed>, review: array<array-key, mixed>, review_job: array<array-key, mixed>, mode: array<array-key, mixed>}
     */
    private function sectionsOf(array $projects): array
    {
        $sections = ['watch' => [], 'build' => [], 'protected' => [], 'cleanup' => [], 'size' => [], 'names' => [], 'tiers' => [], 'review' => [], 'review_job' => [], 'mode' => []];
        foreach ($projects as $name => $project) {
            self::assertIsArray($project);
            $key = ReviewSizeLimitConfiguration::keyOf($name, $project['name'] ?? null);
            $sections['names'][] = $key;
            $sections['watch'] += $this->keyed($project, 'watch', $name);
            $sections['build'] += $this->wrapped($project, 'build', $name);
            $sections['protected'] += $this->wrapped($project, 'protected_paths', $name);
            $sections['cleanup'][$name] = array_intersect_key($project, array_flip(['clean_other_branches', 'clean-other-branches', 'keep_branches', 'keep-branches']));
            $sections['size'] += $this->keyed($project, ReviewSizeLimitConfiguration::KEY, $key);
            // Only a project that maps its tiers, because the projects tree needs every tier mapped; under the name the tree keys it by.
            $sections['tiers'] += $this->wrapped($project, 'tiers', $key);
            $sections['review'] += $this->keyed($project, 'review', $name);
            $sections['review_job'] += $this->keyed($project, 'review_job', $name);
            $sections['mode'] += $this->wrapped($project, 'mode', $name);
        }

        return $sections;
    }

    /**
     * @param array<array-key, mixed> $project
     *
     * @return array<array-key, mixed>
     */
    private function keyed(array $project, string $key, int|string $under): array
    {
        return array_key_exists($key, $project) ? [$under => $project[$key]] : [];
    }

    // Under its own key, because config/packages/ai.php hands these trees the setting inside a map of the project.
    /**
     * @param array<array-key, mixed> $project
     *
     * @return array<array-key, mixed>
     */
    private function wrapped(array $project, string $key, int|string $under): array
    {
        return array_map(static fn (mixed $value): array => [$key => $value], $this->keyed($project, $key, $under));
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

    // As config/packages/ai.php lists them, so a provider neither named nor keyed is left out.
    /**
     * @param array<string, mixed>    $file
     * @param array<array-key, mixed> $tierProjects
     *
     * @return array{listed: array<string, list<string>>, codex?: array{model: string, effort: string}, projects: array<array-key, Tiers>}
     */
    private function aiOf(array $file, array $tierProjects): array
    {
        /** @var array{accounts: array<string, list<string>>, codex?: array{model: string, effort: string}, projects: array<array-key, Tiers>} $ai */
        $ai = new Processor()->processConfiguration(new ProjectsConfiguration(), [array_intersect_key($file, ['accounts' => true, Provider::Codex->configKey() => true]) + ['projects' => $tierProjects]]);
        $named = is_array($file['accounts'] ?? null) ? array_map(static fn (int|string $key): string => str_replace('-', '_', (string) $key), array_keys($file['accounts'])) : [];
        $ai['listed'] = array_intersect_key($ai['accounts'], array_flip([...$named, ...$this->keyedProviders]));

        return $ai;
    }
}
