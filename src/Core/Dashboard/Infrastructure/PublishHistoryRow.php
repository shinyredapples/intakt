<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Twig\Environment;

// Announced only once the commit stored the row, so an open History page never shows an event the database took back.
#[AsEventListener]
final readonly class PublishHistoryRow
{
    public const string TEMPLATE = 'dashboard/stream/history_row.stream.html.twig';

    public function __construct(
        private Environment $twig,
        private Ledger $ledger,
        private LiveUpdates $updates,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(LedgerEventAppended $appended): void
    {
        $recorded = $appended->recorded;

        try {
            $this->updates->publish(new LiveEvent(DashboardTopics::HISTORY, $this->streamOf($recorded), self::updateIdOf($recorded->id)));
            // Boundary: logs a row that could not be published and swallows it, because the event is stored and the page shows it on reload.
        } catch (Throwable $failure) {
            $this->logger->warning('A history row was not published.', ['event' => $recorded->id->toRfc4122(), 'exception' => $failure]);
        }
    }

    // A URN, because the hub's event ids should be IRIs; the page names the same id as the cursor it resumes after.
    public static function updateIdOf(Uuid $event): string
    {
        return 'urn:uuid:'.$event->toRfc4122();
    }

    private function streamOf(RecordedEvent $recorded): string
    {
        $row = $this->rowOf($recorded);

        return $this->twig->render(self::TEMPLATE, [
            'row' => $row,
            'project_names' => null === $row->project ? [] : [$row->project],
        ]);
    }

    // Only the round's own rows are read, and only for a row that names no project, so a pushed reviewer's or judge's row lists under its project as a reload lists it.
    private function rowOf(RecordedEvent $recorded): HistoryRow
    {
        $row = HistoryRow::of($recorded);

        if (!$row->takesProjectFromRound()) {
            return $row;
        }

        $rowsOfRound = array_map(HistoryRow::of(...), iterator_to_array($this->ledger->readMentioning(new Mentions((string) $row->round)), false));

        return $row->inProjectOf(History::projectOfRound($rowsOfRound));
    }
}
