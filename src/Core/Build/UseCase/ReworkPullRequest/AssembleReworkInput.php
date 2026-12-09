<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\HeadActList;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Reads and records only, because the rework run builds and pushes (#4396); the input is the task, the head's act list, other reviews, failed check names (#4395, D2), the review lane's failed-job count for the head (#4672) and the branch.
final readonly class AssembleReworkInput
{
    public function __construct(
        private TaskOfChange $tasks,
        private BranchOfChange $branches,
        private HeadActList $actLists,
        private HeadReviews $reviews,
        private ChangeTexts $texts,
        private Ledger $ledger,
    ) {
    }

    // The failed checks the decision read, because a rerun that passed since then would leave a rework accepted for red CI with no check to fix.
    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ReworkInputNotAssembled
     */
    public function assemble(ReworkRequest $request, OpenChange $change, array $failedChecks): ReworkInput
    {
        $rework = $this->reworkOf($request, $change, $failedChecks);
        $input = new ReworkInput($this->tasks->taskOf($request, $change), $this->branches->branchOf($request, $change), $rework, $change->head->hash);

        $this->record($request, $change, $rework);

        return $input;
    }

    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    private function reworkOf(ReworkRequest $request, OpenChange $change, array $failedChecks): Rework
    {
        $published = $this->texts->publishedOf($request->project, $change->id);

        return new Rework(
            $this->actLists->of($request->project, $change->id->value, $change->head),
            null,
            $published->title."\n\n".$published->body,
            $failedChecks,
            $this->reviews->writtenOn($request->project, $change->id, $change->head),
            $this->failedJobsOf($request, $change),
        );
    }

    // The newest send-back of this exact head, because a count recorded for an older head says nothing about the work that is there now.
    private function failedJobsOf(ReworkRequest $request, OpenChange $change): ?int
    {
        $failedJobs = null;
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $request->project) as $recorded) {
            $payload = json_decode($recorded->event->payload, true);
            if (is_array($payload) && $change->head->hash === ($payload['head'] ?? null) && is_string($payload['change'] ?? null) && ChangeAddress::sameChange($payload['change'], $change->id->value) && is_int($payload['failed_jobs'] ?? null)) {
                $failedJobs = $payload['failed_jobs'];
            }
        }

        return $failedJobs;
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
