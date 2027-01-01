<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Dashboard\Domain\HistorySource;
use Intakt\Core\Dashboard\Domain\HistoryTopic;
use Intakt\Core\Dashboard\UseCase\ShowHistory\ShowHistoryController;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ShowHistoryController::class)]
#[UsesClass(History::class)]
#[UsesClass(HistoryRow::class)]
#[UsesClass(HistorySource::class)]
#[UsesClass(HistoryTopic::class)]
#[UsesClass(PayloadFields::class)]
final class ShowHistoryControllerTest extends DashboardPageTestCase
{
    public function testTheHistoryPageListsLedgerEventsNewestFirst(): void
    {
        $this->record(['actor' => 'owner', 'project' => 'alpha', 'before' => 'low', 'after' => 'high']);
        $this->record(['actor' => 'maintainer', 'project' => 'beta', 'expires_at' => '2026-12-01T10:00:00+00:00']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertResponseIsSuccessful();
        self::assertSame(['maintainer', 'owner'], $crawler->filter('.ledger .who')->each(static fn ($who): string => $who->text()));
        self::assertSame('2026-12-01 10:00:00 UTC', $crawler->filter('.ledger tbody tr')->first()->filter('td')->last()->text());
        self::assertSame('low → high', $crawler->filter('.ledger tbody tr')->last()->filter('.change')->text());
    }

    public function testOlderHistoryKeepsItsPlaceWhenAnEntryArrivesAndAllEntriesRemainAvailable(): void
    {
        $this->browser->disableReboot();
        foreach (range(1, 251) as $number) {
            $this->record(['actor' => 'owner-'.$number, 'project' => 'alpha']);
        }
        $first = $this->browser->request('GET', '/history?project=alpha');
        self::assertCount(250, $first->filter('.ledger .who'));
        self::assertSame('owner-251', $first->filter('.ledger .who')->first()->text());
        $older = $first->selectLink('Older entries')->link();
        self::assertStringContainsString('project=alpha', $older->getUri());
        $this->record(['actor' => 'new', 'project' => 'alpha']);

        $last = $this->browser->click($older);
        self::assertCount(1, $last->filter('.ledger .who'));
        self::assertSame('owner-1', $last->filter('.ledger .who')->text());
        self::assertCount(252, $this->browser->click($last->selectLink('Load all entries')->link())->filter('.ledger .who'));
    }

    // The test environment has no hub key (MERCURE_JWT_SECRET is empty), so no listener can be authorized, as when the hub is down or not set up.
    public function testTheHistoryPageListsEveryRowWithoutAStreamSourceWhenTheHubCannotAuthorizeAListener(): void
    {
        $this->record(['actor' => 'owner']);
        $this->record(['actor' => 'maintainer']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('turbo-mercure-stream-source'));
        self::assertSame(['maintainer', 'owner'], $crawler->filter('#history-rows .who')->each(static fn (Crawler $who): string => $who->text()));
    }

    public function testAChangeShowsTheValueBeforeAndTheValueAfterAroundTheMocksArrow(): void
    {
        $this->record(['actor' => 'owner', 'before' => 'low', 'after' => 'high']);

        $change = $this->browser->request('GET', '/history')->filter('.ledger td.change');

        self::assertSame(['low', 'high'], $change->filter('b')->each(static fn (Crawler $value): string => $value->text()));
        self::assertSame('→', $change->filter('.arrow')->text());
    }

    public function testTheHistoryPageLinksToTrendsAsASubTabAndMarksLedgerAsCurrent(): void
    {
        $this->record(['actor' => 'owner']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertSame('Ledger', $crawler->filter('.subtabs a[aria-current="page"]')->text());
        self::assertSame('/trends', $crawler->filter('.subtabs a:not([aria-current])')->attr('href'));
    }

    public function testTheRailMarksHistoryAsTheCurrentPlace(): void
    {
        $crawler = $this->browser->request('GET', '/history');

        self::assertSame(['history'], $crawler->filter('.rail [aria-current="page"]')->each(static fn (Crawler $item): string => (string) $item->attr('data-k')));
    }

    public function testAFullHistoryRowHasAKeyboardStopForHorizontalScrolling(): void
    {
        $this->record(['actor' => 'owner', 'project' => 'sample', 'before' => 'low', 'after' => 'high', 'expires_at' => '2026-12-01T10:00:00+00:00']);

        $scroll = $this->browser->request('GET', '/history?project=sample')->filter('.table-scroll');

        self::assertSame(['0', 'region', 'History'], [$scroll->attr('tabindex'), $scroll->attr('role'), $scroll->attr('aria-label')]);
    }

    public function testTheLedgerOffersTheMocksFilterChipsAndATextFilter(): void
    {
        $this->record(['actor' => 'owner']);

        $toolbar = $this->browser->request('GET', '/history')->filter('.filters[role="group"][data-history-filter]');

        self::assertSame(['Everything', 'From the dashboard', 'By Intakt', 'Limits', 'Projects', 'Accounts'], $toolbar->filter('button.fchip')->each(static fn (Crawler $chip): string => $chip->text()));
        self::assertSame(['true', 'false', 'false', 'false', 'false', 'false'], $toolbar->filter('button.fchip')->each(static fn (Crawler $chip): string => (string) $chip->attr('aria-pressed')));
        self::assertSame('Filter by text', $toolbar->filter('label[for="history-text"]')->text());
        self::assertCount(1, $toolbar->filter('input#history-text[type="search"]'));
    }

    public function testARowWithAnActorComesFromTheDashboardAndOneWithoutFromIntakt(): void
    {
        $this->record(['actor' => 'owner']);
        $this->record(['project' => 'alpha']);

        $rows = $this->browser->request('GET', '/history')->filter('.ledger tbody tr');

        self::assertSame(['intakt', 'dashboard'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-source')));
        self::assertSame('Intakt', $rows->first()->filter('.who')->text());
    }

    public function testARowWithAnEmptyProjectGetsNoProjectsTopicAndNoDataProject(): void
    {
        $this->record(['actor' => 'owner', 'project' => '']);

        $row = $this->browser->request('GET', '/history')->filter('.ledger tbody tr');

        self::assertNull($row->attr('data-project'));
        self::assertStringNotContainsString('projects', (string) $row->attr('data-topics'));
    }

    public function testARowWithAnEmptyActorIsFromIntaktWithTheUnnamedActorLabel(): void
    {
        $this->record(['actor' => '']);

        $row = $this->browser->request('GET', '/history')->filter('.ledger tbody tr');

        self::assertSame('intakt', $row->attr('data-source'));
        self::assertSame('Intakt', $row->filter('.who')->text());
    }

    public function testADashboardStopWithoutAnActorIsFromTheDashboardAndShowsDashboardAsItsWho(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerStopRequested, '{"round":"round-1","reviewer":"reviewer-1"}'));

        $row = $this->browser->request('GET', '/history')->filter('.ledger tbody tr');

        self::assertSame('dashboard', $row->attr('data-source'));
        self::assertSame('Dashboard', $row->filter('td.who')->text());
    }

    public function testACooledDownAccountIsALimitAndAnAccountRowAndAProjectRowIsAProjectsRow(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::AccountCooledDown, json_encode(['account' => 'sample', 'until' => '2026-12-01T10:00:00+00:00'], JSON_THROW_ON_ERROR)));
        $this->record(['project' => 'alpha']);
        $this->record(['actor' => 'owner']);

        $rows = $this->browser->request('GET', '/history')->filter('.ledger tbody tr');

        self::assertSame(['', 'projects', 'limits accounts'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-topics')));
    }

    public function testTheEmptyLineForFilteredRowsStartsHidden(): void
    {
        $this->record(['actor' => 'owner']);

        $crawler = $this->browser->request('GET', '/history');

        $status = $crawler->filter('p.history-none[role="status"]:not([hidden])');
        self::assertSame('', $status->text());
        self::assertSame('No entries match. Clear the filter to see everything.', $status->attr('data-none'));
    }

    public function testAHistoryRowWithoutAChangeShowsNoArrow(): void
    {
        $this->record(['actor' => 'owner', 'before' => 'same', 'after' => 'same']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertStringNotContainsString('→', $crawler->filter('.ledger tbody tr')->text());
    }

    public function testAProjectLinkKeepsEveryProjectsRowsSoTheFilterCanShowThemAgain(): void
    {
        $this->record(['actor' => 'owner', 'project' => 'alpha']);
        $this->record(['actor' => 'maintainer', 'project' => 'beta']);

        $crawler = $this->browser->request('GET', '/history?project=beta');

        self::assertSame(['beta', 'alpha'], $crawler->filter('.ledger tbody tr')->each(static fn ($row): string => (string) $row->attr('data-project')));
    }

    public function testAProjectWithOnlyWatcherEventsCanBeChosenInTheHistoryFilter(): void
    {
        // The watcher's payload for a main that fails to boot, because no review or build follows it and the shared filter never lists such a project.
        $payload = ['project' => 'beta', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'sample', 'reason' => 'sample'];
        $this->ledger->append(new LedgerEvent(LedgerEventKind::MainBootFailed, json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->browser->request('GET', '/history?project=beta');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.ledger tr[data-project="beta"]'));
        self::assertCount(1, $crawler->filter('#projfilter option[value="beta"][selected]'));
    }

    public function testTheHistoryFilterOffersItsRowsProjectsInNameOrderWithTheOthers(): void
    {
        $round = Uuid::v7()->toRfc4122();
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, json_encode(['round' => $round, 'project' => 'Beta', 'reviewers' => 1, 'change' => 'sample', 'number' => 1, 'task' => 'sample'], JSON_THROW_ON_ERROR)));
        $this->record(['actor' => 'owner', 'project' => 'gamma']);
        $this->record(['actor' => 'owner', 'project' => 'alpha']);
        $this->record(['actor' => 'owner', 'project' => 'alpha']);
        $this->record(['actor' => 'owner', 'project' => '']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertSame(['', 'alpha', 'Beta', 'gamma'], $crawler->filter('#projfilter option')->each(static fn ($option): string => (string) $option->attr('value')));
    }

    public function testTheHistoryToolbarOffersItsOwnProjectPickerForAPhoneWhoseTopBarHasNone(): void
    {
        $this->record(['actor' => 'owner', 'project' => 'Alpha']);
        $this->record(['actor' => 'owner', 'project' => 'Beta']);

        $picker = $this->browser->request('GET', '/history?project=Beta')->filter('main [data-history-filter] select#history-project[name="project"]');

        self::assertSame('Project', $picker->attr('aria-label'));
        self::assertSame(['', 'Alpha', 'Beta'], $picker->filter('option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertSame(['Beta'], $picker->filter('option[selected]')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
    }

    public function testTheHistoryPageMarksOnlyTheProjectsOutsideTheSharedFilterAsItsOwn(): void
    {
        $round = Uuid::v7()->toRfc4122();
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, json_encode(['round' => $round, 'project' => 'Beta', 'reviewers' => 1, 'change' => 'sample', 'number' => 1, 'task' => 'sample'], JSON_THROW_ON_ERROR)));
        $this->record(['actor' => 'owner', 'project' => 'Beta']);
        $this->record(['actor' => 'owner', 'project' => 'alpha']);

        $crawler = $this->browser->request('GET', '/history');

        self::assertSame(['alpha'], $crawler->filter('#projfilter option[data-page-option]')->each(static fn ($option): string => (string) $option->attr('value')));
    }

    public function testTheHistoryPageShowsASecretOnlyAsItsFingerprint(): void
    {
        $this->record(['actor' => 'owner', 'fingerprint' => 'ab12cd', 'before' => 'sk-old-secret', 'after' => 'sk-new-secret']);

        $this->browser->request('GET', '/history');

        self::assertSelectorTextContains('.fingerprint code', 'ab12cd');
        self::assertStringNotContainsString('-secret', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheHistoryPageShowsAnEmptyStateWhenTheLedgerHasNoEvents(): void
    {
        $crawler = $this->browser->request('GET', '/history');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.ledger tbody tr'));
        self::assertStringContainsString('No history yet', $crawler->text());
    }

    /**
     * @param array<string, string> $payload
     */
    private function record(array $payload): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, json_encode($payload, JSON_THROW_ON_ERROR)));
    }
}
