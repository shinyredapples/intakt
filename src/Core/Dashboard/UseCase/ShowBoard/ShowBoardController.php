<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowBoard;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardColumnPage;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\InfrastructureRow;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\SetupStep;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerMoment;
use Intakt\Core\Dashboard\Infrastructure\BoardLedgerRead;
use Intakt\Core\Dashboard\Infrastructure\HeadBannerLines;
use Intakt\Core\Dashboard\Infrastructure\LedgerFailingHeads;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerWaitingHeads;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\RememberedForgeVerdict;
use Intakt\Core\Dashboard\Infrastructure\SampleChangeSource;
use Intakt\Core\Dashboard\Infrastructure\WaitingCount;
use Intakt\Core\Dashboard\UseCase\RunSetup\RunSetupController;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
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
    public function __construct(
        private BoardLedgerRead $boardRead,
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
        private HeadBannerLines $headBannerLines,
        private ReviewProxy $reviewProxy,
    ) {
    }

    // One read of the rows that place the cards and the banners' lines (#5268), the cards placed from it inside its snapshot and the build tasks read from the kept state in it too, so a row appended or a status published meanwhile cannot show the banners, the cards and Working now at two moments (#5085); only the shown cards then read their reviewer and usage rows (#4859), the pull request banners taking only the lines they show.
    #[Route('/', name: DashboardRoutes::SHOW_BOARD, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        [$events, $read] = $this->boardRead->placedNow(fn (BoardLedgerMoment $moment): array => [$moment->events, $this->reviewPages->cardReadAt($moment)]);
        $placed = $read->board();
        $headLines = $this->headBannerLines->of($events);

        // Only on a demo install, because an install without the sample has nothing on the setup wizard to start and keeps the board's own opening; it lands on the Ready step, which holds the recorded review and the first review's start.
        if ($placed->hasNoReview() && $this->sample->hasRepository()) {
            return $this->variesByDevice($this->redirectTo(DashboardRoutes::RUN_SETUP, [RunSetupController::STEP => SetupStep::Ready->value]));
        }

        if ($this->landsOnWaiting($request)) {
            return $this->variesByDevice($this->quietRoundOf($placed) ?? $this->redirectTo(DashboardRoutes::LIST_WAITING));
        }

        // One reading for the Needs you card and the You badge, so a notice that clears meanwhile cannot show one without the other.
        $waiting = $this->waiting->stillRunningOldestFirst();
        $handedOver = $this->waiting->handedOver();
        $stalled = $this->waiting->stalledBlockers();
        $advisories = $this->waiting->advisoryAlerts();
        $project = $this->knownProject($placed, $request->query->getString('project'));
        // Only the cards the column pages show are priced and marked; the pages are chosen again on the priced board, because a page names its cards by identity (#4858).
        $shown = $this->columnPagesOf($placed, $project, $request);
        $board = $read->shownWith($this->cardsOn($shown));

        return $this->variesByDevice(new Response($this->pages->render($request, 'dashboard/board.html.twig', [
            'board' => $board,
            'pages' => $this->columnPagesOf($board, $project, $request),
            'scope' => $project ?? '',
            'paged_column' => $request->query->getString('column'),
            'linked_project' => $project,
            'waiting_for_proxy' => $this->waitingForProxy(),
            'failing' => array_map($this->redacted(...), $this->failingHeads->in($headLines)),
            'failing_mains' => array_map($this->redactedMain(...), $this->failingMains->in($events)),
            'not_fetched' => $this->waitingHeads->notFetchedIn($headLines),
            'working' => $board->whoIsWorking(),
            'waiting' => $waiting,
            'handed_over' => $handedOver,
            'stalled_blockers' => $stalled,
            'advisory_alerts' => $advisories,
            'waiting_listed' => count($waiting) + count($handedOver) + count($stalled) + count($advisories),
            'now' => $this->clock->now(),
            'columns' => $board->shownColumns(),
            'coming_next' => $board->comingNext(),
            'infrastructure' => $this->infrastructureRow(),
        ])));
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
        if (!$newest instanceof Review || $this->waiting->now() > 0) {
            return null;
        }

        return $this->redirectTo(DashboardRoutes::SHOW_REVIEW, ['round' => $newest->latest()->round]);
    }

    // A link to a project with no card on the board shows every project, because a scope no card carries would show no card at all.
    private function knownProject(Board $board, string $project): ?string
    {
        // No project is named '', and an ordinary board request names none, so it skips the scan of every column.
        if ('' === $project) {
            return null;
        }
        $known = array_any(BoardColumn::cases(), static fn (BoardColumn $column): bool => array_any($board->cardsIn($column), static fn (Review $card): bool => $card->project === $project));

        return $known ? $project : null;
    }

    // Only the column a Show more link names gets its later page, because a link pages one column (#4875); it is named by the slug its id carries.
    /**
     * @return array<string, BoardColumnPage>
     */
    private function columnPagesOf(Board $board, ?string $project, Request $request): array
    {
        $paged = $request->query->getString('column');
        // Read before the columns, so a malformed page answers 400 whichever column the link names.
        $page = $request->query->getInt('page', 1);
        $pages = [];

        foreach ($board->shownColumns() as $column) {
            $pages[$column->value] = $board->pageOf($column, $project, $column->slug() === $paged ? $page : 1);
        }

        return $pages;
    }

    /**
     * @param array<string, BoardColumnPage> $pages
     *
     * @return list<Review>
     */
    private function cardsOn(array $pages): array
    {
        return array_merge([], ...array_map(static fn (BoardColumnPage $page): array => $page->cards, array_values($pages)));
    }

    // Redacted because the detail can quote the engine's own words.
    /**
     * @return array{detail: string, command: ?string}|null
     */
    private function waitingForProxy(): ?array
    {
        $problem = $this->reviewProxy->problem();

        return $problem instanceof ReviewProxyUnavailable ? ['detail' => $this->redactor->redact($problem->detail), 'command' => $problem->command] : null;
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
}
