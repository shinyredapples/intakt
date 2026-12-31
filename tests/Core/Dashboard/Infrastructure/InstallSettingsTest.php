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
use Intakt\Core\Dashboard\Infrastructure\SignIn;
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

// Through the trees as ai.php sends it, so values match.
/**
 * @phpstan-import-type Cleanup from InstallSettings
 * @phpstan-import-type Panel from InstallSettings
 * @phpstan-import-type Rates from InstallSettings
 * @phpstan-import-type Routing from InstallSettings
 * @phpstan-import-type Tiers from InstallSettings
 * @phpstan-import-type Watch from InstallSettings
 */
#[CoversClass(InstallSettings::class)]
#[CoversClass(SignIn::class)]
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
        self::assertEquals(new SettingInForce('33.33333333333333%', SettingOrigin::Default), $settings->urgentShare);
        self::assertEquals(new SettingInForce('symfony, doctrine', SettingOrigin::Default), $settings->trustedVendors);
        self::assertSame(SettingOrigin::Default, $settings->packageTypes->origin);
        self::assertSame('Not set', $settings->tiers->default->value);
        self::assertSame('200,000 characters', $settings->reviewSizeLimit->default->value);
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

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function installRows(): iterable
    {
        yield 'five-hour ceiling' => [['budget' => ['ceilings' => ['five-hour' => 70]]], 'fiveHourCeiling', '70%'];
        yield 'weekly ceiling' => [['budget' => ['ceilings' => ['weekly' => 99.999]]], 'weeklyCeiling', '99.999%'];
        yield 'smallest ceiling' => [['budget' => ['ceilings' => ['weekly' => 1]]], 'weeklyCeiling', '1%'];
        yield 'no reserve' => [['github' => ['reserve_percent' => 0]], 'githubReserve', '0%'];
        yield 'forever' => [['retention' => ['conversation_days' => 'forever']], 'conversationsKept', 'Forever'];
        yield 'one day' => [['retention' => ['conversation_days' => 1]], 'conversationsKept', '1 day'];
        yield 'prices without a day' => [['budget' => ['prices' => ['m' => ['input' => 1, 'output' => 1]]]], 'prices', '1 model, price date unknown'];
        yield 'a byte above a GiB' => [['disk' => ['min_free_bytes' => 1024 ** 3 + 1]], 'diskFreeSpace', '1,073,741,825 bytes'];
        yield 'one and a half GiB' => [['disk' => ['min_free_bytes' => 1536 * 1024 ** 2]], 'diskFreeSpace', '1,536 MiB'];
        yield 'one KiB' => [['disk' => ['min_free_bytes' => 1024]], 'diskFreeSpace', '1 KiB'];
        yield 'most bytes' => [['disk' => ['min_free_bytes' => PHP_INT_MAX]], 'diskFreeSpace', '9,223,372,036,854,775,807 bytes'];
        yield 'most files' => [['disk' => ['min_free_inodes' => PHP_INT_MAX]], 'diskFreeFiles', '9,223,372,036,854,775,807 files'];
        foreach ([[0.333335, '33.3335'], [0.07, '7'], [0.29, '29'], [0.005, '0.5'], [1e-7, '0.00001'], [1e-16, '0.00000000000001'], [0.1 + 0.2, '30.000000000000004'], [1, '100'], [0, '0']] as [$share, $shown]) {
            yield 'urgent share '.$shown => [['maintainer' => ['urgent_share' => $share]], 'urgentShare', $shown.'%'];
        }
        yield 'no vendors' => [['composer_policy' => ['trusted_vendors' => []]], 'trustedVendors', 'None listed'];
        yield 'accounts' => [['accounts' => ['claude_code' => ['main', 'spare'], 'codex' => ['team']]], 'accounts', 'claude_code: main, spare; codex: team'];
        yield 'codex' => [['codex' => ['model' => 'gpt-5', 'effort' => 'high']], 'codex', 'gpt-5, high effort'];
        yield 'github reserve' => [['github' => ['reserve-percent' => 5]], 'githubReserve', '5%'];
        yield 'conversations kept' => [['retention' => ['conversation-days' => 7]], 'conversationsKept', '7 days'];
        yield 'price date' => [['budget' => ['price-date' => '2026-11-13']], 'prices', 'None, price date 2026-11-13'];
        yield 'free disk space' => [['disk' => ['min-free-bytes' => 1024 ** 3]], 'diskFreeSpace', '1 GiB'];
        yield 'free file slots' => [['disk' => ['min-free-inodes' => 5000]], 'diskFreeFiles', '5,000 files'];
        yield 'urgent share' => [['maintainer' => ['urgent-share' => 0.5]], 'urgentShare', '50%'];
        yield 'trusted vendors' => [['composer_policy' => ['trusted-vendors' => ['acme']]], 'trustedVendors', 'acme'];
        yield 'package types' => [['composer_policy' => ['package-types' => ['library']]], 'packageTypes', 'library'];
    }

    /**
     * @param array<string, mixed> $file
     */
    #[DataProvider('installRows')]
    public function testAValueTheTreesAcceptIsShownAsItIsAndComesFromTheProjectFile(array $file, string $row, string $value): void
    {
        self::assertEquals(new SettingInForce($value, SettingOrigin::ProjectFile), get_object_vars($this->settingsOf($file))[$row]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function projectRows(): iterable
    {
        $digest = '@sha256:'.str_repeat('0a', 32);
        yield 'issue label' => [['watch' => self::WATCH + ['eligibility-label' => 'ready']], 'issueLabel', 'ready'];
        yield 'strong-tier files' => [['build' => ['sensitive-paths' => ['config/**']]], 'sensitivePaths', 'config/**'];
        yield 'setbacks that raise the tier' => [['build' => ['escalate-on' => ['stall']]], 'escalateOn', 'stall'];
        yield 'clean up other branches' => [['clean-other-branches' => true], 'cleanOtherBranches', 'On'];
        yield 'branches kept' => [['keep-branches' => ['release']], 'keepBranches', 'release'];
        yield 'build tier' => [['build' => ['tier' => 'strong']], 'buildTier', 'strong'];
        yield 'protected files' => [['protected_paths' => ['bin/check', '.github']], 'protectedFiles', 'bin/check, .github'];
        yield 'files on a hard floor alone' => [['approval_floors' => ['approval_system' => ['bin/check'], 'permissions' => ['.github']]], 'protectedFiles', 'bin/check, .github'];
        yield 'files on a hard floor beside others' => [['protected_paths' => ['AGENTS.md'], 'approval_floors' => ['approval_system' => ['bin/check']]], 'protectedFiles', 'AGENTS.md, bin/check'];
        yield 'no protected files' => [['protected_paths' => []], 'protectedFiles', 'None listed'];
        yield 'largest review size limit' => [['review_size_limit' => PHP_INT_MAX], 'reviewSizeLimit', '9,223,372,036,854,775,807 characters'];
        yield 'tiers' => [['tiers' => self::TIERS], 'tiers', 'light: anthropic f, up to 4,000 output tokens; standard: anthropic s, up to 8,000 output tokens; strong: anthropic g, up to 16,000 output tokens, then openai o'];
        yield 'review job' => [['review_job' => ['image' => 'php:8.5']], 'reviewJob', 'php:8.5'];
        yield 'mode' => [['mode' => 'reviewer-for-loop'], 'mode', 'reviewer-for-loop'];
        yield 'review job digest' => [['review_job' => ['image' => 'r:5000/i'.$digest]], 'reviewJob', '[redacted]'];
        yield 'review job sign-in' => [['review_job' => ['image' => 'u:p@r/i'.$digest]], 'reviewJob', '[redacted]'];
        yield 'review job short digest' => [['review_job' => ['image' => 'r:5000/i@sha256:d']], 'reviewJob', '[redacted]'];
        yield 'review job IPv6, tag' => [['review_job' => ['image' => '[::1]:5/i:t'.$digest]], 'reviewJob', '[redacted]'];
        yield 'review job bad IPv6' => [['review_job' => ['image' => '[a:deadbeef]/r'.$digest]], 'reviewJob', '[redacted]'];
        yield 'review job spaced sign-in' => [['review_job' => ['image' => 'u:123 v'.$digest]], 'reviewJob', '[redacted]'];
        yield 'review job bad port' => [['review_job' => ['image' => 'u:v/r'.$digest]], 'reviewJob', '[redacted]'];
        yield 'watched repository' => [['watch' => self::WATCH + ['github' => 'acme/alpha']], 'watchedRepository', '/fixture, base main, GitHub acme/alpha, task: review'];
    }

    /**
     * @param array<string, mixed> $project
     */
    #[DataProvider('projectRows')]
    public function testAProjectsOwnValueIsListedAsItsOverride(array $project, string $row, string $value): void
    {
        $this->assertOverride($value, $project, $row);
    }

    /**
     * @return iterable<string, array{array<array-key, array<string, mixed>>, string, ProjectOverride}>
     */
    public static function namedProjects(): iterable
    {
        $watch = self::WATCH + ['name' => 'alpha', 'eligibility_label' => 'ready'];
        yield 'watch, renamed' => [['original' => ['watch' => $watch]], 'issueLabel', new ProjectOverride('alpha', 'ready')];
        yield 'watch, in a list' => [[['name' => 'alpha', 'watch' => $watch]], 'issueLabel', new ProjectOverride('alpha', 'ready')];
        yield 'size limit, renamed' => [['original' => ['name' => 'alpha', 'review_size_limit' => 350000]], 'reviewSizeLimit', new ProjectOverride('alpha', '350,000 characters')];
        yield 'size limit, in a list' => [[['name' => 'alpha', 'review_size_limit' => 350000]], 'reviewSizeLimit', new ProjectOverride('alpha', '350,000 characters')];
        yield 'build tier, renamed' => [['original' => ['name' => 'alpha', 'build' => ['tier' => 'strong']]], 'buildTier', new ProjectOverride('original', 'strong')];
    }

    /**
     * @param array<array-key, array<string, mixed>> $projects
     */
    #[DataProvider('namedProjects')]
    public function testAProjectIsListedUnderTheKeyItsTreeReads(array $projects, string $row, ProjectOverride $override): void
    {
        $this->assertOverrides([$override], $projects, $row);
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

    public function testAnAccountTheFileDoesNotListIsShownAsADefault(): void
    {
        $this->keyedProviders = ['anthropic', 'codex'];
        $settings = $this->settingsOf(['accounts' => ['openai-compatible' => ['default']]]);

        // Codex's note names no key, since listing checks no login file.
        self::assertEquals(new SettingInForce('openai_compatible: default; anthropic: default (default account, its key is set); codex: default (default account)', SettingOrigin::ProjectFile), $settings->accounts);
    }

    public function testWithoutAccountsListedTheAccountsSayNone(): void
    {
        self::assertEquals(new SettingInForce('None', SettingOrigin::Default), $this->settingsOf([])->accounts);
    }

    public function testWithoutASectionCodexIsNotSet(): void
    {
        self::assertEquals(new SettingInForce('Not set', SettingOrigin::Default), $this->settingsOf([])->codex);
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
        yield 'digits, space' => ['https://u:123 v@h/a', 'https://[redacted]@h/a'];
        yield 'digits' => ['https://u:8080@h/a', 'https://[redacted]@h/a'];
        yield 'scp password' => ['u:v@h:a', '[redacted]@h:a'];
        yield 'git as the host' => ['git@h:v@h:a', '[redacted]@h:a'];
        yield 'ssh' => ['ssh://u:v@h/a', 'ssh://[redacted]@h/a'];
        yield 'transport' => ['x::https://u:v@h/a', '[redacted]@h/a'];
        yield 'encoded query' => ['https://h/a%3Fv', '[redacted]'];
        yield 'encoded address' => ['https%3A%2F%2Fu%3Av%2540h', '[redacted]'];
        yield 'scp form, another user' => ['u@h:a?v', '[redacted]@h:a?[redacted]'];
        yield 'scp form, no user' => ['h:a.git?v', 'h:a.git?[redacted]'];
        yield 'encoded scp form' => ['u%40h%3Aa', '[redacted]'];
        yield 'user and host only' => ['t@h.xy/a', '[redacted]@h.xy/a'];
        yield 'user and a .git path' => ['t@h/a.git', '[redacted]@h/a.git'];
        yield '.git path' => ['h/a.git?v', 'h/a.git?[redacted]'];
        yield 'no scheme' => ['h.x/a?k=v', 'h.x/a?[redacted]'];
        yield 'address, bare query' => ['1.2.3.4?v', '1.2.3.4?[redacted]'];
        yield 'no dot, query' => ['h/a?v', 'h/a?[redacted]'];
        yield 'network path, fragment' => ['//h.x/a#v', '//h.x/a#[redacted]'];
        yield 'query or password' => ['https://u:v?v@h', '[redacted]'];
        yield 'space, query or password' => ['https://u:123 v?v@h/a', '[redacted]'];
        yield 'space, slash' => ['https://u:123 v/v@h/a', 'https://[redacted]@h/a'];
        yield 'space, two @' => ['https://u:123 v@v@h/a', 'https://[redacted]@h/a'];
        yield 'space, encoded @' => ['https://u:123 v%40h/a', '[redacted]'];
        yield 'no scheme, encoded space' => ['u:v%20@h', '[redacted]'];
        yield 'encoded space and @' => ['u:v%20w%40h', '[redacted]'];
        yield 'encoded space and query' => ['h:a%20b%3Fv', '[redacted]'];
        yield 'no path' => ['t@h.xy/', '[redacted]@h.xy/'];
        yield 'no host' => ['u:v@', '[redacted]@'];
        yield 'encoded tab' => ['u:v%09w%40h', '[redacted]'];
        yield 'encoded often' => ['u:v%25252525252540h', '[redacted]'];
        yield 'encoded @ digits' => ['https://u:v%25%34%30h/a', '[redacted]'];
        yield 'encoded ? digits' => ['h/a%25%33%46v', '[redacted]'];
    }

    #[DataProvider('addresses')]
    public function testAnAddressIsMaskedAsTheRepositoryAndHidesATaskWhole(string $address, string $shown): void
    {
        foreach (['Review %s', '[%s]', '"%s"', '[repo](%s)', 'Review https://h:80/a then %s', '%s, ask a@b.example'] as $task) {
            $watch = ['repository' => $address, 'base' => 'main', 'task' => sprintf($task, $address)];

            $this->assertOverride($shown.', base main, task: '.InstallSettings::HIDDEN_TASK, ['watch' => $watch], 'watchedRepository');
        }
    }

    public function testAnOrdinaryTaskIsShownAsItIs(): void
    {
        foreach (['Note: Foo::bar() at 12:30!', 'Is it "done"?', 'Fix #123', 'Ask a@b.example, is it ready?', 'Note: is it #12?', 'Read https://h:80/a (and http://h/b)', '@team, 100% of 20%25'] as $task) {
            $this->assertOverride('/fixture, base main, task: '.$task, ['watch' => ['task' => $task] + self::WATCH], 'watchedRepository');
        }
    }

    public function testEveryRowOfThePageHasItsValuesInATable(): void
    {
        $tested = array_column([...iterator_to_array(self::installRows(), false), ...iterator_to_array(self::projectRows(), false)], 1);

        // Not these, since they have their own tests.
        self::assertSame(['port', 'projectFile', 'modelPrices', 'reviewPanel'], array_values(array_diff(array_keys(get_object_vars($this->settingsOf([]))), $tested)));
    }

    public function testAPanelsRulesAndItsTechnicalWriterAreListedWithWhatTriggersThem(): void
    {
        $code = ['role' => 'code', 'tier' => 'strong', 'provider' => 'anthropic', 'prompt' => 'Review.', 'budget' => 10];
        $review = ['quorum' => 'majority', 'reviewers' => [$code], 'rules' => [['min_lines' => 400, 'paths' => ['config/**'], 'reviewers' => [['role' => 'security'] + $code]]], 'technical_writer' => array_diff_key($code, ['role' => true]) + ['paths' => ['docs/**']]];
        $settings = $this->settingsOf(['projects' => ['alpha' => ['tiers' => self::TIERS, 'review' => $review]]]);

        self::assertSame('Quorum majority; code (strong, anthropic, budget 10, "Review."); from 400 changed lines or on config/**: security (strong, anthropic, budget 10, "Review."); on docs/**: technical writer (strong, anthropic, budget 10, "Review.")', $settings->reviewPanel->overrides[0]->value);
    }

    // Every text carries the marker, so a row showing one unredacted fails.
    public function testNoTextOfTheProjectFileReachesThePageUnredacted(): void
    {
        $settings = $this->settingsWith(self::SECRET);
        $shown = json_encode($settings, JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString(self::SECRET, $shown);
        $redacted = array_filter(get_object_vars($settings), static fn (mixed $row): bool => str_contains(json_encode($row, JSON_THROW_ON_ERROR), '[redacted]'));
        self::assertSame(['projectFile', 'modelPrices', 'trustedVendors', 'packageTypes', 'accounts', 'codex', 'issueLabel', 'sensitivePaths', 'protectedFiles', 'keepBranches', 'watchedRepository', 'tiers', 'reviewPanel', 'reviewJob'], array_keys($redacted));
    }

    public function testEachFreeTextWithAnAddressIsHiddenWhole(): void
    {
        $settings = $this->settingsWith('u:v@');
        $tier = 'anthropic [redacted], up to %s output tokens, then openai [redacted]';
        $member = '(strong, anthropic, budget 1, "[redacted]")';

        self::assertSame(['[redacted]', '[redacted], high effort', '[redacted]'], [$settings->projectFile->value, $settings->codex->value, $settings->modelPrices[0]->model]);
        self::assertEquals([
            'issueLabel' => '[redacted]',
            'sensitivePaths' => '[redacted], src/a*c',
            'protectedFiles' => '[redacted]',
            'keepBranches' => '[redacted]',
            'watchedRepository' => '[redacted]@, base [redacted], GitHub acme/[redacted], task: '.InstallSettings::HIDDEN_TASK,
            'tiers' => sprintf("strong: $tier; standard: $tier; light: $tier", '16,000', '8,000', '4,000'),
            'reviewPanel' => "Quorum all; [redacted] $member; on [redacted]: [redacted] $member; on [redacted]: technical writer $member",
            'reviewJob' => '[redacted]',
        ], array_map(static fn (ProjectDefault $row): string => $row->overrides[0]->value, array_filter(get_object_vars($settings), static fn (mixed $row): bool => $row instanceof ProjectDefault && [] !== $row->overrides)));
        $this->assertOverride('/fixture, base main, task: '.InstallSettings::HIDDEN_TASK, ['watch' => ['task' => 'u:v＠h'] + self::WATCH], 'watchedRepository');
        foreach (['"h: a?v"', 'See a?b/*.php'] as $task) {
            $this->assertOverride('/fixture, base main, task: '.InstallSettings::HIDDEN_TASK, ['watch' => ['task' => $task] + self::WATCH], 'watchedRepository');
        }
    }

    private function settingsWith(string $text): SettingsInForce
    {
        $member = ['tier' => 'strong', 'provider' => 'anthropic', 'prompt' => $text, 'budget' => 1];
        $reviewer = ['role' => $text] + $member;
        $tier = ['provider' => 'anthropic', 'model' => $text, 'substitutes' => [['provider' => 'openai', 'model' => $text]]];

        return $this->settingsOf([
            'accounts' => ['claude_code' => [self::SECRET]],
            'codex' => ['model' => $text, 'effort' => 'high'],
            'budget' => ['prices' => [$text => ['input' => 1, 'output' => 2]]],
            'composer_policy' => ['trusted_vendors' => [self::SECRET], 'package_types' => [self::SECRET]],
            'projects' => [$text => [
                'watch' => ['repository' => $text, 'base' => $text, 'task' => $text, 'github' => 'acme/'.self::SECRET, 'eligibility_label' => $text],
                'build' => ['sensitive_paths' => [$text, 'src/a*c']],
                'protected_paths' => [$text],
                'keep_branches' => [$text],
                'tiers' => array_fill_keys(['strong', 'standard', 'light'], $tier),
                'review' => ['quorum' => 'all', 'reviewers' => [$reviewer], 'rules' => [['paths' => [$text], 'reviewers' => [$reviewer]]], 'technical_writer' => $member + ['paths' => [$text]]],
                'review_job' => ['image' => $text],
            ]],
        ], null, $text);
    }

    /**
     * @param array<string, mixed> $project
     */
    private function assertOverride(string $value, array $project, string $row): void
    {
        $this->assertOverrides([new ProjectOverride('alpha', $value)], ['alpha' => $project], $row);
    }

    /**
     * @param list<ProjectOverride>                  $overrides
     * @param array<array-key, array<string, mixed>> $projects
     */
    private function assertOverrides(array $overrides, array $projects, string $row): void
    {
        $setting = get_object_vars($this->settingsOf(['projects' => $projects]))[$row];
        self::assertInstanceOf(ProjectDefault::class, $setting);
        self::assertEquals($overrides, $setting->overrides);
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
        // For every project, since ai.php does so.
        $routing = $this->processedProjects(new BuildRoutingConfiguration(), array_replace($sections['names'], $sections['build']));
        /** @var array<string, array{protected_paths: list<string>}> $protected */
        $protected = $this->processedProjects(new ProtectedPathsConfiguration(), $sections['protected_paths']);
        /** @var array<string, Cleanup> $cleanups */
        $cleanups = $this->processedProjects(new BranchCleanupConfiguration(), array_filter($sections['cleanup'], static fn (mixed $cleanup): bool => [] !== $cleanup));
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
            ReviewSizeLimitConfiguration::limitsOf(array_keys($sections['names']), $sections[ReviewSizeLimitConfiguration::KEY]),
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

    // Split as ai.php does, since each tree refuses the others' keys.
    /**
     * @param array<array-key, mixed> $projects
     *
     * @return array<string, array<array-key, mixed>>
     */
    private function sectionsOf(array $projects): array
    {
        $sections = array_fill_keys(['names', 'watch', 'review', 'review_job', ReviewSizeLimitConfiguration::KEY, 'build', 'protected_paths', 'mode', 'tiers', 'cleanup'], []);
        foreach ($projects as $name => $project) {
            self::assertIsArray($project);
            $key = ReviewSizeLimitConfiguration::keyOf($name, $project['name'] ?? null);
            $sections['names'][$key] = [];
            foreach (array_intersect_key(['watch' => $name, 'review' => $name, 'review_job' => $name, ReviewSizeLimitConfiguration::KEY => $key], $project) as $section => $under) {
                $sections[$section][$under] = $project[$section];
            }
            // Under its own key, as the trees get it; tiers only when mapped, since the tree needs all.
            foreach (array_intersect_key(['build' => $name, 'mode' => $name, 'tiers' => $key], $project) as $section => $under) {
                $sections[$section][$under] = [$section => $project[$section]];
            }
            // Both keys in one tree, since a floor's files join the protected ones there.
            $protection = array_intersect_key($project, array_flip(['protected_paths', 'approval_floors']));
            if ([] !== $protection) {
                $sections['protected_paths'][$name] = $protection;
            }
            $sections['cleanup'][$name] = array_intersect_key($project, array_flip(['clean_other_branches', 'clean-other-branches', 'keep_branches', 'keep-branches']));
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

    // As ai.php lists them, so an unnamed, unkeyed provider is left out.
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
