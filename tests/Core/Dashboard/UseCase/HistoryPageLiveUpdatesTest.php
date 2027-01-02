<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Dom\AdjacentPosition;
use Dom\Element;
use Dom\HTMLDocument;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Dashboard\Domain\HistorySource;
use Intakt\Core\Dashboard\Domain\HistoryTopic;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\PublishHistoryRow;
use Intakt\Core\Dashboard\UseCase\ShowHistory\ShowHistoryController;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Twig\Environment;

#[CoversClass(ShowHistoryController::class)]
#[CoversClass(PublishHistoryRow::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(History::class)]
#[UsesClass(HistoryRow::class)]
#[UsesClass(HistorySource::class)]
#[UsesClass(HistoryTopic::class)]
#[UsesClass(PayloadFields::class)]
final class HistoryPageLiveUpdatesTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    private const string ROUND = '0199a3c0-0000-7000-8000-000000000001';

    // Port 9 (discard) on the loopback, where nothing listens, so the hub refuses every connection.
    private const string UNREACHABLE_HUB = 'http://localhost:9/.well-known/mercure';

    private ?string $secretBefore = null;

    /**
     * @var list<Update>
     */
    private array $published = [];

    public function testTheApplicationPublishesEveryStoredLedgerEventToTheHistoryPage(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('debug:event-dispatcher'));

        $tester->execute(['event' => LedgerEventAppended::class]);

        self::assertStringContainsString(PublishHistoryRow::class.'::__invoke()', $tester->getDisplay());
    }

    public function testAnAppendedLedgerEventChangesAnOpenHistoryPageAsAReloadShowsIt(): void
    {
        $this->record(['actor' => 'owner', 'project' => 'alpha', 'before' => 'low', 'after' => 'high']);
        $page = $this->openHistoryPage();

        $this->publishStored($this->record(['actor' => 'maintainer', 'project' => 'beta']));
        $this->pushTo($page);

        self::assertSame($this->rowsOf($this->openHistoryPage()), $this->rowsOf($page));
        self::assertSame(['maintainer', 'owner'], array_map(static fn (Element $who): string => (string) $who->textContent, iterator_to_array($page->querySelectorAll('.ledger tbody .who'))));
    }

    public function testAPushedReviewerRowTakesTheProjectOfItsRoundsStartAsAReloadDoes(): void
    {
        $this->recordOf(LedgerEventKind::ReviewStarted, ['round' => self::ROUND, 'project' => 'beta']);
        $page = $this->openHistoryPage();

        $this->publishStored($this->recordOf(LedgerEventKind::ReviewerStarted, ['round' => self::ROUND]));
        $this->pushTo($page);

        self::assertSame($this->rowsOf($this->openHistoryPage()), $this->rowsOf($page));
        self::assertSame(['beta', 'beta'], array_map(static fn (Element $row): string => (string) $row->getAttribute('data-project'), iterator_to_array($page->querySelectorAll('.ledger tbody tr'))));
    }

    public function testTheHistoryPageListsItsStoredRowsAndStillSubscribesWhileTheConfiguredHubIsUnreachable(): void
    {
        $log = new BufferingLogger();
        $publisher = $this->publisherTo(new Hub(self::UNREACHABLE_HUB, new StaticTokenProvider('token'), httpClient: HttpClient::create(['no_proxy' => '*'])), $log);

        $publisher(new LedgerEventAppended($this->record(['actor' => 'owner'])));
        $publisher(new LedgerEventAppended($this->record(['actor' => 'maintainer'])));
        $page = $this->openHistoryPage();

        self::assertSame(['A live dashboard update was not published.', 'A live dashboard update was not published.'], array_map(static fn (mixed $record): mixed => is_array($record) ? $record[1] ?? null : null, $log->cleanLogs()));
        self::assertSame(['maintainer', 'owner'], array_map(static fn (Element $who): string => (string) $who->textContent, iterator_to_array($page->querySelectorAll('.ledger tbody .who'))));
        self::assertCount(1, $page->querySelectorAll('turbo-mercure-stream-source'));
    }

    public function testTheFirstEventFillsAnEmptyHistoryPageWithItsTableAndFilters(): void
    {
        $page = $this->openHistoryPage();

        $this->publishStored($this->record(['actor' => 'owner', 'project' => 'alpha']));
        $this->pushTo($page);

        self::assertNull($page->getElementById('history-empty'));
        self::assertNotNull($page->querySelector('[data-history-filter]'));
        self::assertSame($this->rowsOf($this->openHistoryPage()), $this->rowsOf($page));
    }

    public function testAHistoryPageThatReadNoRowSubscribesFromTheEarliestEventTheHubKeeps(): void
    {
        $source = $this->openHistoryPage()->querySelector('turbo-mercure-stream-source');

        self::assertNotNull($source);
        self::assertStringEndsWith('&last_event_id=earliest', (string) $source->getAttribute('src'));
    }

    public function testAHistoryPageSubscribesAfterTheNewestRowItReadUnderThatRowsUpdateId(): void
    {
        $this->record(['actor' => 'owner']);
        $newest = $this->record(['actor' => 'maintainer']);

        $source = $this->openHistoryPage()->querySelector('turbo-mercure-stream-source');
        $this->publishStored($newest);

        self::assertNotNull($source);
        self::assertStringEndsWith('&last_event_id='.rawurlencode((string) $this->published[0]->getId()), (string) $source->getAttribute('src'));
    }

    public function testTheHistoryPageListensPrivatelyToTheShellAndTheHistoryTopicThroughOneSource(): void
    {
        $sources = $this->openHistoryPage()->querySelectorAll('turbo-mercure-stream-source');

        self::assertCount(1, $sources);
        $source = $sources->item(0);
        self::assertNotNull($source);
        self::assertTrue($source->hasAttribute('private'));
        self::assertStringContainsString('match='.rawurlencode(DashboardTopics::SHELL), (string) $source->getAttribute('src'));
        self::assertStringContainsString('match='.rawurlencode(DashboardTopics::HISTORY), (string) $source->getAttribute('src'));
    }

    public function testAnOlderPageListensOnlyToTheShellWhileTheFullHistoryStillTakesLiveRows(): void
    {
        $this->browser->disableReboot();
        $this->record(['actor' => 'older']);
        $cursor = $this->record(['actor' => 'newer'])->id->toRfc4122();
        $older = $this->browser->request('GET', '/history?after='.$cursor);
        $source = (string) $older->filter('turbo-mercure-stream-source')->attr('src');

        self::assertSame('older', $older->filter('.ledger .who')->text());
        self::assertStringContainsString(rawurlencode(DashboardTopics::SHELL), $source);
        self::assertStringNotContainsString(rawurlencode(DashboardTopics::HISTORY), $source);
        self::assertStringNotContainsString('last_event_id', $source);

        $all = $this->browser->request('GET', '/history?all=1&after='.$cursor);
        $live = (string) $all->filter('turbo-mercure-stream-source')->attr('src');
        self::assertCount(2, $all->filter('.ledger .who'));
        self::assertStringContainsString(rawurlencode(DashboardTopics::HISTORY), $live);
        self::assertStringContainsString('last_event_id', $live);
    }

    public function testEveryDashboardPageGrantsTheHistoryTopicSoASharedCookieKeepsAHistoryTabListening(): void
    {
        self::assertContains(DashboardTopics::HISTORY, LivePageRendering::listenerGrants()['exact']);
    }

    public function testAnotherDashboardPageSubscribesWithoutACursor(): void
    {
        $this->record(['actor' => 'owner']);

        $source = $this->browser->request('GET', '/projects')->filter('turbo-mercure-stream-source');

        self::assertStringNotContainsString('last_event_id', (string) $source->attr('src'));
        self::assertStringNotContainsString(rawurlencode(DashboardTopics::HISTORY), (string) $source->attr('src'));
    }

    #[Override]
    protected function setUp(): void
    {
        $before = $_SERVER['MERCURE_JWT_SECRET'] ?? null;
        $this->secretBefore = is_string($before) ? $before : null;
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = bin2hex(random_bytes(16));
        parent::setUp();
        $this->givenTheDownloadedScriptsExist();
    }

    #[Override]
    protected function tearDown(): void
    {
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = $this->secretBefore ?? '';
        $this->removeTheStandIns();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $payload
     */
    private function record(array $payload): RecordedEvent
    {
        return $this->recordOf(LedgerEventKind::OwnerAsked, $payload);
    }

    /**
     * @param array<string, string> $payload
     */
    private function recordOf(LedgerEventKind $kind, array $payload): RecordedEvent
    {
        $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)));
        $recorded = array_last([...$this->ledger->readInOrder()]);
        self::assertInstanceOf(RecordedEvent::class, $recorded);

        return $recorded;
    }

    private function openHistoryPage(): HTMLDocument
    {
        $this->browser->request('GET', '/history');
        self::assertResponseIsSuccessful();

        return HTMLDocument::createFromString((string) $this->browser->getResponse()->getContent(), LIBXML_NOERROR);
    }

    // Assembled here from the container's Twig, because the container inlines its hub, so a recording one cannot be set there.
    private function publishStored(RecordedEvent $recorded): void
    {
        $hub = new MockHub('http://localhost/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update): string {
            $this->published[] = $update;

            return (string) $update->getId();
        });

        $this->publisherTo($hub, new NullLogger())(new LedgerEventAppended($recorded));
    }

    private function publisherTo(HubInterface $hub, LoggerInterface $log): PublishHistoryRow
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new PublishHistoryRow($twig, $this->ledger, new MercureLiveUpdates($hub, $log), $log);
    }

    // Applied to the page opened before the event, because that is the page the hub hands the update to.
    private function pushTo(HTMLDocument $page): void
    {
        self::assertNotSame([], $this->published);
        foreach ($this->published as $update) {
            $this->applyStream($page, $update->getData());
        }
    }

    /**
     * @return list<string>
     */
    private function rowsOf(HTMLDocument $page): array
    {
        return array_values(array_map(static fn (Element $row): string => $row->outerHTML, iterator_to_array($page->querySelectorAll('.ledger tbody tr'))));
    }

    // Does what Turbo does with each stream of an update, where a target the page lacks is skipped; a test counts the applied ones, so a stream that reaches no page still fails.
    private function applyStream(HTMLDocument $page, string $streams): void
    {
        $applied = 0;
        foreach (HTMLDocument::createFromString('<!DOCTYPE html>'.$streams, LIBXML_NOERROR)->querySelectorAll('turbo-stream') as $stream) {
            $target = $page->getElementById((string) $stream->getAttribute('target'));
            if (!$target instanceof Element) {
                continue;
            }
            $content = (string) $stream->querySelector('template')?->innerHTML;
            ++$applied;
            match ($stream->getAttribute('action')) {
                'replace' => $target->outerHTML = $content,
                'prepend' => $target->insertAdjacentHTML(AdjacentPosition::AfterBegin, $content),
                default => self::fail('The stream has an action this test does not apply.'),
            };
        }

        self::assertSame(1, $applied, 'Exactly one stream of an update applies to a page.');
    }
}
