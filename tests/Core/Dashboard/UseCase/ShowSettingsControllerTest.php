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
use Intakt\Core\Dashboard\UseCase\ShowSettings\ShowSettingsController;
use Intakt\Core\Platform\Contract\Redactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ShowSettingsController::class)]
#[UsesClass(InstallSettings::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(ProjectFileKeys::class)]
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
        $page = $this->browser->request('GET', '/settings');

        self::assertResponseIsSuccessful();
        self::assertSame(['#general', '#defaults', '#notifications', '#danger'], $page->filter('nav.snav a')->each(static fn (Crawler $link): ?string => $link->attr('href')));
        self::assertSame(['general', 'defaults', 'notifications', 'danger'], $page->filter('section.sgroup')->each(static fn (Crawler $group): ?string => $group->attr('id')));
        self::assertSame(['General', 'Project defaults', 'Notifications', 'Danger zone'], $page->filter('section.sgroup > h2')->each(static fn (Crawler $heading): string => $heading->text()));
    }

    public function testEachGroupTakesTheKeyboardWhenTheIndexJumpsToIt(): void
    {
        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['-1', '-1', '-1', '-1'], $page->filter('section.sgroup')->each(static fn (Crawler $group): ?string => $group->attr('tabindex')));
    }

    public function testThePortShowsTheValueInForceAndThatItComesFromConfig(): void
    {
        $row = $this->browser->request('GET', '/settings')->filter('#s-port');

        self::assertSame('7780', $row->filter('.ctl .v')->text());
        self::assertSame('Config', $row->filter('.ctl .from')->text());
        self::assertStringContainsString('set DASHBOARD_PORT', $row->filter('.d')->text());
    }

    public function testWithNoProjectFileTheInstallWideValuesAreTheDefaults(): void
    {
        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['90%', 'Default'], [$page->filter('#s-five-hour .v')->text(), $page->filter('#s-five-hour .from')->text()]);
        self::assertSame(['20%', 'Default'], [$page->filter('#s-github-reserve .v')->text(), $page->filter('#s-github-reserve .from')->text()]);
        self::assertSame(['30 days', 'Default'], [$page->filter('#s-conversations .v')->text(), $page->filter('#s-conversations .from')->text()]);
    }

    public function testAValueTheProjectFileSetsSaysSoAndAProjectOverrideNamesItsProject(): void
    {
        $this->showSettings(['budget' => ['ceilings' => ['weekly' => 75]], 'projects' => ['alpha' => ['watch' => ['eligibility_label' => 'ready']]]]);

        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['75%', 'Project file'], [$page->filter('#s-weekly .v')->text(), $page->filter('#s-weekly .from')->text()]);
        self::assertSame(['intakt', 'Default'], [$page->filter('#s-label .v')->text(), $page->filter('#s-label .from')->text()]);
        self::assertSame(['alpha uses ready (project file).'], $page->filter('#s-label .txt p.d + p.d')->each(static fn (Crawler $line): string => $line->text()));
    }

    public function testAProjectFileThatINTAKTCONFIGNamesSaysSoAndEachModelShowsItsRates(): void
    {
        $this->showSettings(['budget' => ['prices' => ['m' => ['input' => 3, 'output' => 15]]]], 'var/data/intakt.yaml', ['m' => ['input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75]]);

        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['var/data/intakt.yaml', 'Set by INTAKT_CONFIG'], [$page->filter('#s-file .v')->text(), $page->filter('#s-file .from')->text()]);
        self::assertSame(['m: $3 input, $15 output, $0.3 cache read, $3.75 cache write per million tokens.'], $page->filter('#s-prices .txt p.d + p.d')->each(static fn (Crawler $line): string => $line->text()));
    }

    public function testACredentialInAWatchedRepositorysAddressIsRedacted(): void
    {
        $this->showSettings(['projects' => ['alpha' => ['watch' => ['repository' => 'x']]]]);

        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['alpha uses https://[redacted]@example.com/alpha.git, base main, task: review (project file).'], $page->filter('#s-watch .txt p.d + p.d')->each(static fn (Crawler $line): string => $line->text()));
        self::assertStringNotContainsString(self::SECRET, (string) $this->browser->getResponse()->getContent());
    }

    public function testEveryRowSaysWhereItsValueComesFromAndOffersNoControl(): void
    {
        $page = $this->browser->request('GET', '/settings');

        $rows = $page->filter('.sgroup .srow');
        self::assertGreaterThan(10, $rows->count());
        self::assertSame($rows->count(), $page->filter('.sgroup .srow .ctl .from')->count(), 'every row names its origin');
        self::assertCount(0, $page->filter('.settings input, .settings select, .settings button, .settings form'));
    }

    public function testNotificationsStateTheFixedRuleOfWhatNotifies(): void
    {
        $group = $this->browser->request('GET', '/settings')->filter('#notifications');

        self::assertSame('Intakt only notifies you about things that wait on you: an item waits on you if and only if only you can act on it, and every such item is notified. Everything else stays on the dashboard. This is not a setting.', $group->filter('.rule-note')->text());
        self::assertSame(['Nowhere yet', 'Not built yet'], [$group->filter('#s-channels .v')->text(), $group->filter('#s-channels .from')->text()]);
    }

    public function testProtectedFilesShareAndReserveUseTheirGlossaryTerms(): void
    {
        $page = $this->browser->request('GET', '/settings');

        self::assertSame(['protected', 'share', 'reserve'], $page->filter('#defaults .term')->each(static fn (Crawler $term): ?string => $term->attr('data-term')));
    }

    public function testTheComponentsLinkStandsAtTheBottom(): void
    {
        $page = $this->browser->request('GET', '/settings');

        self::assertSame('/components', $page->filter('.settings > p.muted a')->last()->attr('href'));
        self::assertSame('component reference', $page->filter('.settings > *')->last()->filter('a')->text());
    }

    public function testTheRailMarksSettingsUnderMoreWhileItIsOpen(): void
    {
        $page = $this->browser->request('GET', '/settings');

        self::assertSame('page', $page->filter('.rail a.nav.in-more[data-k="settings"]')->attr('aria-current'));
        self::assertSame('page', $page->filter('.rail button.more')->attr('aria-current'));
        self::assertSame('/settings', $page->filter('#more a')->last()->attr('href'));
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
            ['alpha' => ['repository' => 'https://user:'.self::SECRET.'@example.com/alpha.git', 'base' => 'main', 'task' => 'review', 'eligibility_label' => 'ready']],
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
