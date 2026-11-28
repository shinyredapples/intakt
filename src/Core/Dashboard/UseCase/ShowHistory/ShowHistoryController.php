<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowHistory;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Domain\History;
use Intakt\Core\Dashboard\Infrastructure\FilterProjects;
use Intakt\Core\Dashboard\Infrastructure\LiveHistoryRows;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShowHistoryController
{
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
        $events = $this->ledger->readInOrder();
        $history = History::of($events);
        $names = $this->filter->namesWith($history->projects());
        $newest = null;
        foreach ($events as $event) {
            $newest = $event;
        }

        return new Response($this->pages->render($request, 'dashboard/history.html.twig', [
            'history' => $history,
            'linked_project' => $project,
            'project_names' => $names,
            // The shared live filter update lists only the shared names, so the shell keeps these and their choice when it arrives.
            'page_projects' => array_values(array_diff($names, $this->filter->names())),
            'topics' => [DashboardTopics::HISTORY],
            // The hub replays every row published after the newest event read here, so a row stored between this read and the page's subscription still arrives. An empty ledger has no event to name, so the hub replays its whole history (Mercure's "earliest"): the first row cannot slip past the page.
            'live_cursor' => $newest instanceof RecordedEvent ? LiveHistoryRows::hubIdOf($newest) : self::EARLIEST,
        ]));
    }
}
