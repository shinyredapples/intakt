<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\ProjectDefault;
use Intakt\Core\Dashboard\Domain\ProjectOverride;
use Intakt\Core\Dashboard\Domain\SettingInForce;
use Intakt\Core\Dashboard\Domain\SettingOrigin;
use Intakt\Core\Dashboard\Domain\SettingsInForce;
use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\InstallSettings;
use Intakt\Core\Dashboard\Infrastructure\ProjectFileKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type ProjectFile array{
 *     budget?: array{ceilings?: array{five-hour?: int, weekly?: int}, prices?: array<string, array<string, int>>, price_date?: string},
 *     github?: array{reserve_percent?: int},
 *     retention?: array{conversation_days?: int|'forever'},
 *     projects?: array<string, array{watch?: array{eligibility_label?: string, repository?: string}, build?: array{tier?: string}, protected_paths?: list<string>}>,
 * }
 */
#[CoversClass(InstallSettings::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(ProjectFileKeys::class)]
#[UsesClass(ProjectDefault::class)]
#[UsesClass(ProjectOverride::class)]
#[UsesClass(SettingInForce::class)]
#[UsesClass(SettingOrigin::class)]
#[UsesClass(SettingsInForce::class)]
final class InstallSettingsTest extends TestCase
{
    public function testWithAnEmptyProjectFileEveryValueIsTheDefaultAndThePortComesFromConfig(): void
    {
        $settings = $this->settingsOf([]);

        self::assertEquals(new SettingInForce('7781', SettingOrigin::Config), $settings->port);
        self::assertEquals(new SettingInForce('90%', SettingOrigin::Default), $settings->fiveHourCeiling);
        self::assertEquals(new SettingInForce('20%', SettingOrigin::Default), $settings->githubReserve);
        self::assertEquals(new SettingInForce('30 days', SettingOrigin::Default), $settings->conversationsKept);
        self::assertEquals(new SettingInForce('None', SettingOrigin::Default), $settings->prices);
    }

    public function testAValueTheFileSetsComesFromTheProjectFileEvenWhenItEqualsTheDefault(): void
    {
        $settings = $this->settingsOf(['budget' => ['ceilings' => ['weekly' => 90]], 'github' => ['reserve_percent' => 20]]);

        self::assertEquals(new SettingInForce('90%', SettingOrigin::ProjectFile), $settings->weeklyCeiling);
        self::assertEquals(new SettingInForce('90%', SettingOrigin::Default), $settings->fiveHourCeiling);
        self::assertEquals(new SettingInForce('20%', SettingOrigin::ProjectFile), $settings->githubReserve);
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

    public function testThePricesNameHowManyModelsAndTheirDay(): void
    {
        $settings = $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => 1], 'n' => ['input' => 2]], 'price_date' => '2026-11-13']]);

        self::assertEquals(new SettingInForce('2 models, prices of 2026-11-13', SettingOrigin::ProjectFile), $settings->prices);
    }

    public function testPricesWithoutADaySayTheDayIsUnknown(): void
    {
        self::assertSame('1 model, price date unknown', $this->settingsOf(['budget' => ['prices' => ['m' => ['input' => 1]]]])->prices->value);
    }

    public function testAProjectThatSetsItsOwnIssueLabelIsListedAndOneOnTheDefaultIsNot(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['watch' => ['eligibility_label' => 'ready']], 'beta' => ['watch' => ['repository' => '/r']]]]);

        self::assertEquals(new SettingInForce('intakt', SettingOrigin::Default), $settings->issueLabel->default);
        self::assertEquals([new ProjectOverride('alpha', 'ready')], $settings->issueLabel->overrides);
    }

    public function testAProjectThatSetsItsOwnBuildTierIsListed(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['build' => ['tier' => 'strong']], 'beta' => []]]);

        self::assertSame('standard', $settings->buildTier->default->value);
        self::assertEquals([new ProjectOverride('alpha', 'strong')], $settings->buildTier->overrides);
    }

    public function testAProjectsProtectedFilesAreListedAndAnEmptyListSaysNoneListed(): void
    {
        $settings = $this->settingsOf(['projects' => ['alpha' => ['protected_paths' => ['bin/check', '.github']], 'beta' => ['protected_paths' => []]]]);

        self::assertEquals([new ProjectOverride('alpha', 'bin/check, .github'), new ProjectOverride('beta', 'None listed')], $settings->protectedFiles->overrides);
    }

    /**
     * @param ProjectFile $file
     */
    private function settingsOf(array $file): SettingsInForce
    {
        $budget = $file['budget'] ?? [];
        $days = $file['retention']['conversation_days'] ?? 30;
        $projects = $file['projects'] ?? [];

        return new InstallSettings(
            new DashboardHost(7781),
            'var/data/intakt.yaml',
            ProjectFileKeys::of($file),
            ['five-hour' => (float) ($budget['ceilings']['five-hour'] ?? 90), 'weekly' => (float) ($budget['ceilings']['weekly'] ?? 90)],
            $budget['prices'] ?? [],
            $budget['price_date'] ?? null,
            $file['github']['reserve_percent'] ?? 20,
            'forever' === $days ? null : $days,
            array_map(static fn (array $project): array => ['eligibility_label' => $project['watch']['eligibility_label'] ?? 'intakt'], $projects),
            array_map(static fn (array $project): array => ['tier' => $project['build']['tier'] ?? 'standard'], $projects),
            array_filter(array_map(static fn (array $project): ?array => $project['protected_paths'] ?? null, $projects), static fn (?array $paths): bool => null !== $paths),
        )->inForce();
    }
}
