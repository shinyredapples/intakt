<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowBoard;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardPages;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\InfrastructureRow;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\SetupStep;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\RememberedForgeVerdict;
use Intakt\Core\Dashboard\Infrastructure\SampleChangeSource;
use Intakt\Core\Dashboard\Infrastructure\WaitingCount;
use Intakt\Core\Dashboard\UseCase\RunSetup\RunSetupController;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Server\Contract\AdminApiNotOnLocalhost;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Core\Watcher\Contract\FailingMain;
use Intakt\Core\Watcher\Contract\FailingMains;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class ShowBoardController
{
    // At most six digits, so the number of cards it asks for stays an integer; \z, since $ also matches before a final newline.
    private const string PAGES = '/^[1-9][0-9]{0,5}\z/';

    private const string PROJECT = 'project';

    public function __construct(
        private Ledger $ledger,
        private LedgerReviewPages $reviewPages,
        private LedgerFailingHeads $failingHeads,
        private FailingMains $failingMains,
        private Redactor $redactor,
        private LivePageRendering $pages,
        private SampleChangeSource $sample,
        private UrlGeneratorInterface $urls,
        private WaitingCount $waiting,
        private ClockInterface $clock,
        private ServerStatus $server,
        private RememberedForgeVerdict $forge,
        private LedgerWaitingHeads $waitingHeads,
    ) {
    }

    // One read of the ledger for the cards and the banners, so a line the watcher writes meanwhile cannot show a board from two moments.
    #[Route('/', name: DashboardRoutes::SHOW_BOARD, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $events = $this->ledger->readInOrder();
        $board = $this->reviewPages->cardBoardOf($events, $this->pagesOf($request));

        // Only on a demo install, because an install without the sample has nothing on the setup wizard to start and keeps the board's own opening; it lands on the Ready step, which holds the recorded review and the first review's start.
        if ($board->hasNoReview() && $this->sample->hasRepository()) {
            return $this->variesByDevice($this->redirectTo(DashboardRoutes::RUN_SETUP, [RunSetupController::STEP => SetupStep::Ready->value]));
        }

        if ($this->landsOnWaiting($request)) {
            return $this->variesByDevice($this->quietRoundOf($board) ?? $this->redirectTo(DashboardRoutes::LIST_WAITING));
        }

        // One reading for the Needs you card and the You badge, so a notice that clears meanwhile cannot show one without the other.
        $waiting = $this->waiting->stillRunningOldestFirst();
        $handedOver = $this->waiting->handedOver();

        return $this->variesByDevice(new Response($this->pages->render($request, 'dashboard/board.html.twig', [
            'board' => $board,
            'failing' => array_map($this->redacted(...), $this->failingHeads->in($events)),
            'failing_mains' => array_map($this->redactedMain(...), $this->failingMains->in($events)),
            'not_fetched' => $this->waitingHeads->notFetchedIn($events),
            'working' => $board->whoIsWorking(),
            'waiting' => $waiting,
            'handed_over' => $handedOver,
            'waiting_listed' => count($waiting) + count($handedOver),
            'now' => $this->clock->now(),
            'columns' => $board->shownColumns(),
            'coming_next' => $board->comingNext(),
            'infrastructure' => $this->infrastructureRow(),
            // A Show more link carries the chosen project, so the next page keeps it even where the browser cannot store the choice; the filter offers only listed names, so an unknown one shows every project.
            'linked_project' => $this->textOf($request, self::PROJECT),
        ])));
    }

    // A column or a page count the board does not know (an old or edited address) opens the first page, so a stale link still shows the board. A named project's pages are cut over its own cards, because the project filter then shows only those.
    private function pagesOf(Request $request): BoardPages
    {
        $slug = $this->textOf($request, DashboardRoutes::BOARD_COLUMN);
        $column = array_find(BoardColumn::cases(), static fn (BoardColumn $column): bool => $column->slug() === $slug);
        $pages = $this->textOf($request, DashboardRoutes::BOARD_PAGES) ?? '';

        if (!$column instanceof BoardColumn || 1 !== preg_match(self::PAGES, $pages)) {
            return new BoardPages();
        }

        return new BoardPages(
            column: $column,
            pages: (int) $pages,
            project: $this->textOf($request, self::PROJECT),
        );
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function redirectTo(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }

    // Every answer of the root address varies by device, so a shared cache never hands a desktop's board to a phone or a phone's redirect to a desktop.
    private function variesByDevice(Response $response): Response
    {
        return $response->setVary('Sec-CH-UA-Mobile, User-Agent');
    }

    // A phone opens on what only the owner can act on, or on its newest review while the install is quiet; the Board flag of the dashboard's own Board links skips it, so a tap on Board still shows the board.
    private function landsOnWaiting(Request $request): bool
    {
        if ($request->query->has(DashboardRoutes::BOARD_FLAG)) {
            return false;
        }

        return '?1' === $request->headers->get('Sec-CH-UA-Mobile')
            || str_contains($request->headers->get('User-Agent') ?? '', 'Mobi');
    }

    // A quiet install (nothing waits on the owner, nothing runs) opens its newest review on a phone, because an empty Waiting on you shows nothing of the product (#3142); the notices are read last, so a busy phone is not sent to the database twice.
    private function quietRoundOf(Board $board): ?RedirectResponse
    {
        $newest = $board->newestReviewAtRest();
        if (!$newest instanceof Review || [] !== $this->waiting->stillRunningOldestFirst() || [] !== $this->waiting->handedOver()) {
            return null;
        }

        return $this->redirectTo(DashboardRoutes::SHOW_REVIEW, ['round' => $newest->latest()->round]);
    }

    // Redacted because the cause quotes an exception, which can carry a credential, as the status report does.
    private function redacted(FailingHead $head): FailingHead
    {
        return $head->withCause($this->redactor->redact($head->fault->cause));
    }

    private function redactedMain(FailingMain $main): FailingMain
    {
        return new FailingMain($main->project, $main->main, $main->toolFingerprint, $this->redactor->redact($main->reason));
    }

    // The forge figure comes from the check the doctor runs, so the board and the doctor cannot judge the forge apart (decision D1 of #3826).
    private function infrastructureRow(): InfrastructureRow
    {
        return $this->serverRow()->withForge($this->forge->latest());
    }

    // A refused admin API address shows on the row instead of failing the whole board, because the board is where the owner looks first.
    private function serverRow(): InfrastructureRow
    {
        try {
            $reading = $this->server->read();
        } catch (AdminApiNotOnLocalhost $refused) {
            return InfrastructureRow::refused($this->redactor->redact($refused->getMessage()));
        }

        return InfrastructureRow::of($reading, $this->redactor->redact(...));
    }

    // Read from the whole query, because InputBag refuses an array-valued parameter (column[]=done) with a 400 before the board could fall back to its first page.
    private function textOf(Request $request, string $name): ?string
    {
        $value = $request->query->all()[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
