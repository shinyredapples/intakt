<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowHistory;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Domain\History;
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

    public function __construct(
        private Ledger $ledger,
        private LivePageRendering $pages,
        private FilterProjects $filter,
    ) {
    }

    #[Route('/history', name: DashboardRoutes::SHOW_HISTORY, methods: ['GET'])]
    // The project only chooses the top bar filter: every row stays on the page, so the filter can switch to any project it offers.
    public function __invoke(Request $request, #[MapQueryParameter] ?string $project = null): Response
    {
        $history = History::of($this->ledger->readInOrder());
        $names = $this->filter->namesWith($history->projects());

        return new Response($this->pages->render($request, 'dashboard/history.html.twig', [
            'history' => $history,
            'linked_project' => $project,
            'project_names' => $names,
            // The shared live filter update lists only the shared names, so the shell keeps these and their choice when it arrives.
            'page_projects' => array_values(array_diff($names, $this->filter->names())),
            'topics' => [DashboardTopics::HISTORY],
            'last_event_id' => $history->lastRead instanceof Uuid ? PublishHistoryRow::updateIdOf($history->lastRead) : self::EARLIEST,
        ]));
    }
}
