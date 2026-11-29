<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Dashboard\Domain\HistorySource;
use Intakt\Core\Dashboard\Domain\HistoryTopic;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\PublishHistoryRow;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;
use Twig\Error\RuntimeError;

#[CoversClass(PublishHistoryRow::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(HistoryRow::class)]
#[UsesClass(HistorySource::class)]
#[UsesClass(HistoryTopic::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(History::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(RecordedEvents::class)]
final class PublishHistoryRowTest extends KernelTestCase
{
    private const string ROUND = '0199a3c0-0000-7000-8000-000000000001';
    /**
     * @var list<Update>
     */
    private array $published = [];

    private BufferingLogger $log;

    private Ledger $ledger;

    public function testAStoredLedgerEventIsPublishedPrivatelyOnTheHistoryTopicUnderItsLedgerId(): void
    {
        $recorded = $this->recorded(['actor' => 'owner']);

        $this->publisher($this->twig())(new LedgerEventAppended($recorded));

        self::assertCount(1, $this->published);
        self::assertSame([DashboardTopics::HISTORY], $this->published[0]->getTopics());
        self::assertTrue($this->published[0]->isPrivate());
        self::assertSame('urn:uuid:'.$recorded->id->toRfc4122(), $this->published[0]->getId());
        self::assertSame(PublishHistoryRow::updateIdOf($recorded->id), $this->published[0]->getId());
    }

    public function testTheRowIsPrependedToAListedTableAndFillsTheEmptyStateOfAnEmptyPage(): void
    {
        $this->publisher($this->twig())(new LedgerEventAppended($this->recorded(['actor' => 'owner'])));

        $streams = new Crawler($this->published[0]->getData())->filter('turbo-stream');
        self::assertSame([['prepend', 'history-rows'], ['replace', 'history-empty']], $streams->each(static fn (Crawler $stream): array => [$stream->attr('action'), $stream->attr('target')]));
    }

    public function testTheRowCarriesItsLedgerIdSoTurboListsAnEventOnlyOnce(): void
    {
        $recorded = $this->recorded(['actor' => 'owner']);

        $this->publisher($this->twig())(new LedgerEventAppended($recorded));

        self::assertSame('history-row-'.$recorded->id->toRfc4122(), new Crawler('<table><tbody>'.new Crawler($this->published[0]->getData())->filter('turbo-stream template')->first()->html().'</tbody></table>')->filter('tr')->attr('id'));
    }

    public function testTextOfTheEventIsEscapedSoItCannotCloseTheTemplate(): void
    {
        $this->publisher($this->twig())(new LedgerEventAppended($this->recorded(['actor' => '</template><script>alert(1)</script>'])));

        self::assertStringNotContainsString('<script>', $this->published[0]->getData());
        self::assertStringContainsString('&lt;/template&gt;&lt;script&gt;', $this->published[0]->getData());
    }

    public function testARowThatFailsToRenderIsLoggedAndNotThrown(): void
    {
        $twig = self::createStub(Environment::class);
        $twig->method('render')->willThrowException(new RuntimeError('broken template'));
        $recorded = $this->recorded(['actor' => 'owner']);

        $this->publisher($twig)(new LedgerEventAppended($recorded));

        self::assertSame([], $this->published);
        $records = $this->log->cleanLogs();
        self::assertCount(1, $records);
        $record = $records[0];
        self::assertIsArray($record);
        $context = $record[2] ?? null;
        self::assertIsArray($context);
        self::assertSame(['warning', 'A history row was not published.', $recorded->id->toRfc4122()], [$record[0] ?? null, $record[1] ?? null, $context['event'] ?? null]);
    }

    public function testAReviewerRowNamingOnlyItsRoundIsPublishedUnderTheProjectOfTheRoundsStart(): void
    {
        $start = $this->recorded(['round' => self::ROUND, 'project' => 'beta'], LedgerEventKind::ReviewStarted);
        $reviewer = $this->recorded(['round' => self::ROUND], LedgerEventKind::ReviewerStarted);
        $this->ledgerReading(new RecordedEvents([$start, $reviewer]));

        $this->publisher($this->twig())(new LedgerEventAppended($reviewer));

        self::assertSame(['beta', 'beta'], new Crawler($this->published[0]->getData())->filter('turbo-stream template')->each(static fn (Crawler $template): ?string => new Crawler('<table><tbody>'.$template->html().'</tbody></table>')->filter('tbody tr[id]')->attr('data-project')));
    }

    public function testTheEmptyPagesPickerOffersTheProjectOfTheRoundsStartForAReviewerRow(): void
    {
        $start = $this->recorded(['round' => self::ROUND, 'project' => 'beta'], LedgerEventKind::ReviewStarted);
        $reviewer = $this->recorded(['round' => self::ROUND], LedgerEventKind::ReviewerStarted);
        $this->ledgerReading(new RecordedEvents([$start, $reviewer]));

        $this->publisher($this->twig())(new LedgerEventAppended($reviewer));

        self::assertSame(['', 'beta'], new Crawler($this->published[0]->getData())->filter('turbo-stream template')->last()->filter('#history-project option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
    }

    public function testARowThatNamesItsOwnProjectIsPublishedWithoutReadingTheLedger(): void
    {
        $this->ledgerReading(new RuntimeException('the ledger must not be read'));

        $this->publisher($this->twig())(new LedgerEventAppended($this->recorded(['round' => self::ROUND, 'project' => 'alpha'], LedgerEventKind::ReviewStarted)));

        self::assertCount(1, $this->published);
        self::assertSame([], $this->log->cleanLogs());
    }

    public function testARowWhoseRoundCannotBeReadIsLoggedAndNotPublished(): void
    {
        $this->ledgerReading(new RuntimeException('database gone'));
        $reviewer = $this->recorded(['round' => self::ROUND], LedgerEventKind::ReviewerStarted);

        $this->publisher($this->twig())(new LedgerEventAppended($reviewer));

        self::assertSame([], $this->published);
        self::assertSame(['A history row was not published.'], array_map(static fn (mixed $record): mixed => is_array($record) ? $record[1] ?? null : null, $this->log->cleanLogs()));
    }

    protected function setUp(): void
    {
        $this->log = new BufferingLogger();
        $this->ledger = self::createStub(Ledger::class);
    }

    /**
     * @param array<string, string> $payload
     */
    private function recorded(array $payload, LedgerEventKind $kind = LedgerEventKind::OwnerAsked): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)), new DateTimeImmutable('2026-10-28T12:00:00+00:00'));
    }

    private function ledgerReading(RecordedEvents|RuntimeException $answer): void
    {
        $ledger = self::createStub(Ledger::class);
        $answer instanceof RecordedEvents ? $ledger->method('readMentioning')->willReturn($answer) : $ledger->method('readMentioning')->willThrowException($answer);
        $this->ledger = $ledger;
    }

    private function twig(): Environment
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }

    private function publisher(Environment $twig): PublishHistoryRow
    {
        $hub = new MockHub('http://localhost/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update): string {
            $this->published[] = $update;

            return (string) $update->getId();
        });

        return new PublishHistoryRow($twig, $this->ledger, new MercureLiveUpdates($hub, $this->log), $this->log);
    }
}
