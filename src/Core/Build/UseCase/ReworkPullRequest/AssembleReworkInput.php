<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\HeadActList;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;

// Reads and records only, because the rework run builds and pushes (#4396); the input is the task, the head's act list, other reviews, failed check names (#4395, D2), the review lane's failed-job count for the head (#4672), its CI excerpt when the lane recorded one (#4788), whether a move of main released its hold (#5320) and the branch.
final readonly class AssembleReworkInput
{
    public function __construct(
        private TaskOfChange $tasks,
        private BranchOfChange $branches,
        private HeadActList $actLists,
        private HeadReviews $reviews,
        private ChangeTexts $texts,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // The failed checks and the merge of main the decision read, because a rerun that passed since then would leave a rework accepted for red CI with no check to fix, and only the decision that spent a release may let its run merge main.
    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkInputNotAssembled
     */
    public function assemble(ReworkRequest $request, OpenChange $change, array $failedChecks, bool $mergeMain = false): ReworkInput
    {
        $rework = $this->reworkOf($request, $change, $failedChecks, $mergeMain);
        $input = new ReworkInput($this->tasks->taskOf($request, $change), $this->branches->branchOf($request, $change), $rework, new PullRequestHead($change->id, $change->head));

        $this->record($request, $change, $rework);

        return $input;
    }

    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    private function reworkOf(ReworkRequest $request, OpenChange $change, array $failedChecks, bool $mergeMain): Rework
    {
        $published = $this->texts->publishedOf($request->project, $change->id);
        $sentBack = $this->sentBackOf($request, $change);

        return new Rework(
            $this->actLists->of($request->project, $change->id->value, $change->head),
            $this->excerptOf($sentBack),
            $published->title."\n\n".$published->body,
            $failedChecks,
            $this->reviews->writtenOn($request->project, $change->id, $change->head),
            $sentBack?->failedJobs,
            $sentBack->cause ?? RedCiCause::CiFailed,
            $mergeMain,
        );
    }

    // The newest send-back of this exact head, because a count recorded for an older head says nothing about the work that is there now.
    private function sentBackOf(ReworkRequest $request, OpenChange $change): ?RedCiSentBack
    {
        $sentBack = null;
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $request->project) as $recorded) {
            $payload = $this->payloads->of($recorded, RedCiSentBack::class);
            if ($payload instanceof RedCiSentBack && $payload->isOfHead($change->id->value, $change->head->hash)) {
                $sentBack = $payload;
            }
        }

        return $sentBack;
    }

    // From the same row as the count, so a newer count-only send-back of the head withholds an earlier excerpt; the step name comes from the workflow, so it stays inside the excerpt's fence.
    private function excerptOf(?RedCiSentBack $sentBack): ?string
    {
        $excerpt = $sentBack?->excerpt;

        return $excerpt instanceof RedactedCiExcerpt ? sprintf("Failed step: %s\n\n%s", $excerpt->step, $excerpt->text) : null;
    }

    // Counts only, because the texts are outside text and the ledger rows are read by people and models later.
    /**
     * @throws ReworkInputNotAssembled
     */
    private function record(ReworkRequest $request, OpenChange $change, Rework $rework): void
    {
        $payload = json_encode([
            'project' => $request->project,
            'number' => (string) $request->number,
            'change' => $change->id->value,
            'head' => $change->head->hash,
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
