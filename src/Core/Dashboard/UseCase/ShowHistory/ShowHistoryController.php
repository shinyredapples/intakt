<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowHistory;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Domain\HistoryRow;
use Intakt\Core\Dashboard\Domain\ProjectOrder;
use Intakt\Core\Dashboard\Infrastructure\FilterProjects;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\PublishHistoryRow;
use Intakt\Core\Ledger\Contract\Ledger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final readonly class ShowHistoryController
{
    // The Mercure cursor that replays everything the hub keeps, because a page that read no row has no event to resume after, and a row stored between its read and its subscription must still reach it.
    private const string EARLIEST = 'earliest';

    private const int PAGE_SIZE = 250;

    public function __construct(
        private Ledger $ledger,
        private LivePageRendering $pages,
        private FilterProjects $filter,
    ) {
    }

    #[Route('/history', name: DashboardRoutes::SHOW_HISTORY, methods: ['GET'])]
    // The project only chooses the top bar filter: every project stays on the page, so the filter can switch to any project it offers.
    public function __invoke(Request $request, #[MapQueryParameter] ?string $project = null): Response
    {
        $history = History::of($this->ledger->readInOrder());
        $shared = $this->filter->names();
        $names = ProjectOrder::sorted([...$shared, ...$history->projects()]);

        return new Response($this->pages->render($request, 'dashboard/history.html.twig', [
            ...$this->pageOf($history, $request),
            'linked_project' => $project,
            'project_names' => $names,
            // The shared live filter update lists only the shared names, so the shell keeps these and their choice when it arrives.
            'page_projects' => array_values(array_diff($names, $shared)),
        ]));
    }

    /**
     * @return array{rows: list<HistoryRow>, older: ?string, show_latest: bool, offer_all: bool, topics?: list<string>, last_event_id?: string}
     */
    private function pageOf(History $history, Request $request): array
    {
        $all = $request->query->getBoolean('all');
        $offset = $all ? 0 : $this->offsetAfter($history, $request->query->getString('after'));
        $rows = $all ? $history->rows : array_slice($history->rows, $offset, self::PAGE_SIZE);
        $page = [
            'rows' => $rows,
            'older' => isset($history->rows[$offset + count($rows)]) ? array_last($rows)?->id : null,
            'show_latest' => $all || $offset > 0,
            'offer_all' => !$all && count($history->rows) > self::PAGE_SIZE,
        ];

        // Only a page at the newest entry can prepend live rows because an older page would hide the gap between them.
        if (0 === $offset) {
            $page['topics'] = [DashboardTopics::HISTORY];
            $page['last_event_id'] = $this->resumeAfter($history->lastRead);
        }

        return $page;
    }

    private function offsetAfter(History $history, string $after): int
    {
        $start = '' === $after ? null : array_find_key($history->rows, static fn (HistoryRow $row): bool => $row->id === $after);

        return null === $start ? 0 : $start + 1;
    }

    private function resumeAfter(?Uuid $lastRead): string
    {
        return $lastRead instanceof Uuid ? PublishHistoryRow::updateIdOf($lastRead) : self::EARLIEST;
    }
}
