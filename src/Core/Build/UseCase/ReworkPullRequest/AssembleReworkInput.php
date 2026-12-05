<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeadActList;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Reads and records only, because starting the job and pushing are a later part (#4395, D5); the input is the task, the act list of the latest judged round of the head, other reviewers' texts of the head and the names of the failed checks (#4395, D2).
final readonly class AssembleReworkInput
{
    public function __construct(
        private TaskOfChange $tasks,
        private HeadActList $actLists,
        private HeadReviews $reviews,
        private ChangeTexts $texts,
        private SentBackHead $sentBack,
        private Ledger $ledger,
    ) {
    }

    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkInputNotAssembled
     */
    public function assemble(ReworkRequest $request, OpenChange $change, int $run): BuildBrief
    {
        $rework = $this->reworkOf($request, $change);
        $brief = new BuildBrief($this->tasks->textOf($request, $change), new Decisions(), $rework);

        $this->record($request, $change, $run, $rework);

        return $brief;
    }

    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    private function reworkOf(ReworkRequest $request, OpenChange $change): Rework
    {
        $published = $this->texts->publishedOf($request->project, $change->id);

        return new Rework(
            $this->actLists->of($request->project, $change->id->value, $change->head),
            null,
            $published->title."\n\n".$published->body,
            $this->sentBack->failedChecksOf($request->project, $change),
            $this->reviews->writtenOn($request->project, $change->id, $change->head),
        );
    }

    // Counts only, because the texts are outside text and the ledger rows are read by people and models later.
    /**
     * @throws ReworkInputNotAssembled
     */
    private function record(ReworkRequest $request, OpenChange $change, int $run, Rework $rework): void
    {
        $payload = json_encode([
            'project' => $request->project,
            'number' => (string) $request->number,
            'change' => $change->id->value,
            'head' => $change->head->hash,
            'run' => (string) $run,
            'act_list' => (string) count($rework->actList),
            'other_reviews' => (string) count($rework->otherReviews),
            'failed_checks' => (string) count($rework->failedChecks),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReworkInputAssembled, $payload, ReworkRuns::subjectOf($change)));

        if (!$appended->succeeded()) {
            throw ReworkInputNotAssembled::notRecorded($request, $appended->failure ?? 'no reason given');
        }
    }
}
