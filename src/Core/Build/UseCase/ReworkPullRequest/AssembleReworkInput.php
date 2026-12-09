<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeadActList;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\FailedCiFeedback;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Reads and records only, because the rework run builds and pushes (#4396); the input is the task, the head's act list, other reviews, failed check names (#4395, D2), the CI feedback of red CI (T57) and the branch.
final readonly class AssembleReworkInput
{
    public const string UNREAD_CI = 'CI failed with %d failed %s; its failed jobs could not be read, so the log is withheld.';

    public function __construct(
        private TaskOfChange $tasks,
        private BranchOfChange $branches,
        private HeadActList $actLists,
        private HeadReviews $reviews,
        private ChangeTexts $texts,
        private Ledger $ledger,
        private FailedCiFeedback $ciFeedback,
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
            [] === $failedChecks ? null : $this->ciFeedbackOn($request, $change, count($failedChecks)),
            $published->title."\n\n".$published->body,
            $failedChecks,
            $this->reviews->writtenOn($request->project, $change->id, $change->head),
        );
    }

    // A log that cannot be read, or a forge that limits the read, gives one line with the number of failed checks the decision read, because the send-back never waits for it: see docs/design/05-architecture/14-threat-model.md#ci-log-excerpts.
    private function ciFeedbackOn(ReworkRequest $request, OpenChange $change, int $failedChecks): string
    {
        try {
            return $this->ciFeedback->of($request->project, $change->id, $change->head)->text();
        } catch (ForgeReadFailed|ForgeRateLimited) {
            return sprintf(self::UNREAD_CI, $failedChecks, 1 === $failedChecks ? 'check' : 'checks');
        }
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
