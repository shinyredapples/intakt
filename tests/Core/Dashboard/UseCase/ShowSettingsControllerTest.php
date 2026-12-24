<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ModelPrice;
use Intakt\Core\Dashboard\Domain\ProjectDefault;
use Intakt\Core\Dashboard\Domain\ProjectOverride;
use Intakt\Core\Dashboard\Domain\SettingInForce;
use Intakt\Core\Dashboard\Domain\SettingOrigin;
use Intakt\Core\Dashboard\Domain\SettingsInForce;
use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\InstallSettings;
use Intakt\Core\Dashboard\Infrastructure\ProjectFileKeys;
use Intakt\Core\Dashboard\Infrastructure\RefuseForeignHost;
use Intakt\Core\Dashboard\Infrastructure\SignIn;
use Intakt\Core\Dashboard\UseCase\ShowSettings\ShowSettingsController;
use Intakt\Core\Platform\Contract\Redactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ShowSettingsController::class)]
#[UsesClass(InstallSettings::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(ProjectFileKeys::class)]
#[UsesClass(SignIn::class)]
#[UsesClass(ModelPrice::class)]
#[UsesClass(ProjectDefault::class)]
#[UsesClass(ProjectOverride::class)]
#[UsesClass(SettingInForce::class)]
#[UsesClass(SettingOrigin::class)]
#[UsesClass(SettingsInForce::class)]
#[UsesClass(RefuseForeignHost::class)]
final class ShowSettingsControllerTest extends DashboardPageTestCase
{
    private const string SECRET = 'fixture-credential';

    public function testTheIndexLinksTheFourGroupsInTheOrderTheyStand(): void
    {
        $page = $this->settings();

        self::assertResponseIsSuccessful();
        self::assertSame(['#general', '#defaults', '#notifications', '#danger'], $page->filter('nav.snav a')->each(static fn (Crawler $link): ?string => $link->attr('href')));
        self::assertSame(['general', 'defaults', 'notifications', 'danger'], $page->filter('section.sgroup')->each(static fn (Crawler $group): ?string => $group->attr('id')));
        self::assertSame(['General', 'Project defaults', 'Notifications', 'Danger zone'], $page->filter('section.sgroup > h2')->each($this->text(...)));
    }

    public function testEachGroupTakesTheKeyboardWhenTheIndexJumpsToIt(): void
    {
        $page = $this->settings();

        self::assertSame(['-1', '-1', '-1', '-1'], $page->filter('section.sgroup')->each(static fn (Crawler $group): ?string => $group->attr('tabindex')));
    }

    public function testThePortShowsTheValueInForceAndThatItComesFromConfig(): void
    {
        $row = $this->settings()->filter('#s-port');

        self::assertSame('7780', $row->filter('.ctl .v')->text());
        self::assertSame('Config', $row->filter('.ctl .from')->text());
        self::assertStringContainsString('set DASHBOARD_PORT', $row->filter('.d')->text());
    }

    public function testWithNoProjectFileTheInstallWideValuesAreTheDefaults(): void
    {
        $page = $this->settings();

        self::assertSame(['90%', 'Default'], $this->shown($page, 'five-hour'));
        self::assertSame(['20%', 'Default'], $this->shown($page, 'github-reserve'));
        self::assertSame(['30 days', 'Default'], $this->shown($page, 'conversations'));
        self::assertStringContainsString('in the order Intakt prefers them', $page->filter('#s-accounts .d')->text());
    }

    public function testAValueTheProjectFileSetsSaysSoAndAProjectOverrideNamesItsProject(): void
    {
        $this->showSettings(['budget' => ['ceilings' => ['weekly' => 75]], 'projects' => ['alpha' => ['watch' => ['eligibility_label' => 'ready']]]]);

        $page = $this->settings();

        self::assertSame(['75%', 'Project file'], $this->shown($page, 'weekly'));
        self::assertSame(['intakt', 'Default'], $this->shown($page, 'label'));
        self::assertSame(['alpha uses ready (project file).'], $page->filter('#s-label .txt p.d + p.d')->each($this->text(...)));
    }

    public function testAProjectFileThatINTAKTCONFIGNamesSaysSoAndEachModelShowsItsRates(): void
    {
        $this->showSettings(['budget' => ['prices' => ['m' => ['input' => 3, 'output' => 15]]]], 'var/data/intakt.yaml', ['m' => ['input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75]]);

        $page = $this->settings();

        self::assertSame(['var/data/intakt.yaml', 'Set by INTAKT_CONFIG'], $this->shown($page, 'file'));
        self::assertSame(['m: $3 input, $15 output, $0.3 cache read, $3.75 cache write per million tokens.'], $page->filter('#s-prices .txt p.d + p.d')->each($this->text(...)));
    }

    public function testACredentialInAWatchedRepositorysAddressIsRedacted(): void
    {
        $this->showSettings(['projects' => ['alpha' => ['watch' => ['repository' => 'x']]]]);

        $page = $this->settings();

        self::assertSame(['alpha uses https://[redacted]@example.com/alpha.git, base main, task: '.InstallSettings::HIDDEN_TASK.' (project file).'], $page->filter('#s-watch .txt p.d + p.d')->each($this->text(...)));
        self::assertStringNotContainsString(self::SECRET, (string) $this->browser->getResponse()->getContent());
    }

    public function testEveryRowSaysWhereItsValueComesFromAndOffersNoControl(): void
    {
        $page = $this->settings();

        $rows = $page->filter('.sgroup .srow');
        self::assertGreaterThan(10, $rows->count());
        self::assertSame($rows->count(), $page->filter('.sgroup .srow .ctl .from')->count(), 'every row names its origin');
        self::assertCount(0, $page->filter('.settings input, .settings select, .settings button, .settings form'));
    }

    public function testNotificationsStateTheFixedRuleOfWhatNotifies(): void
    {
        $group = $this->settings()->filter('#notifications');

        self::assertSame('Intakt only notifies you about things that wait on you: an item waits on you if and only if only you can act on it. Today a task handed over to you, a stalled blocker and a filed advisory blocker are pushed; other items that wait on you, such as outages, are listed under You. A filed advisory blocker is not listed under You yet. Everything else stays on the dashboard. This is not a setting.', $group->filter('.rule-note')->text());
        self::assertSame(['Home Assistant', 'Set by variables'], $this->shown($group, 'channels'));
        self::assertStringStartsWith('A task handed over to you, a stalled blocker and a filed advisory blocker are pushed to your phone', $group->filter('#s-channels .d')->text());
        self::assertStringContainsString('Every item that waits on you is listed under You, except a filed advisory blocker, which is not listed there yet.', $group->filter('#s-channels .d')->text());
    }

    public function testProtectedFilesShareAndReserveUseTheirGlossaryTerms(): void
    {
        $page = $this->settings();

        self::assertSame(['protected', 'share', 'reserve'], $page->filter('#defaults .term')->each(static fn (Crawler $term): ?string => $term->attr('data-term')));
    }

    public function testTheComponentsLinkStandsAtTheBottom(): void
    {
        $page = $this->settings();

        self::assertSame('/components', $page->filter('.settings > p.muted a')->last()->attr('href'));
        self::assertSame('component reference', $page->filter('.settings > *')->last()->filter('a')->text());
    }

    public function testTheRailMarksSettingsUnderMoreWhileItIsOpen(): void
    {
        $page = $this->settings();

        self::assertSame('page', $page->filter('.rail a.nav.in-more[data-k="settings"]')->attr('aria-current'));
        self::assertSame('page', $page->filter('.rail button.more')->attr('aria-current'));
        self::assertSame('/settings', $page->filter('#more a')->last()->attr('href'));
    }

    private function settings(): Crawler
    {
        return $this->browser->request('GET', '/settings');
    }

    /**
     * @return list<string>
     */
    private function shown(Crawler $page, string $row): array
    {
        return $page->filter("#s-{$row} .ctl span")->each($this->text(...));
    }

    private function text(Crawler $element): string
    {
        return $element->text();
    }

    /**
     * @param array<string, mixed>                                                                     $file
     * @param array<string, array{input: float, output: float, cache_read: float, cache_write: float}> $prices
     */
    private function showSettings(array $file, ?string $variable = null, array $prices = []): void
    {
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);
        self::getContainer()->set(InstallSettings::class, new InstallSettings(
            new DashboardHost(7780),
            'var/data/intakt.yaml',
            $variable,
            ProjectFileKeys::of($file),
            ['five-hour' => 90.0, 'weekly' => 75.0],
            $prices,
            null,
            20,
            30,
            2 * 1024 ** 3,
            100_000,
            1 / 3,
            ['symfony', 'doctrine'],
            ['library'],
            ['alpha' => ['repository' => 'https://user:'.self::SECRET.'@example.com/alpha.git', 'base' => 'main', 'task' => 'Review [https://u:123 '.self::SECRET.'%40h/a] or git@h:a?t='.self::SECRET, 'eligibility_label' => 'ready']],
            ['alpha' => ['tier' => 'standard', 'sensitive_paths' => [], 'escalate_on' => ['stall']]],
            [],
            ['alpha' => 200_000],
            [],
            [],
            null,
            [],
            [],
            [],
            [],
            $redactor,
        ));
    }
}
