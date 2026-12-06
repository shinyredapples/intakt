<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;

// Read from the pull request's limit notice, not from the decision, because a stop anywhere after the notice leaves the hand-over to a later request that may be refused for another reason first (#1572, D1).
final readonly class DueHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private TaskOfChange $tasks,
    ) {
    }

    // Null while the pull request has not reached its limit, because only the limit notice makes a hand-over due here.
    /**
     * @throws TaskNotHandedOver
     */
    public function of(ReworkRequest $request): ?HandedOverTask
    {
        $notice = $this->limitNoticeOf($request);
        $change = $notice?->text('change');

        if (!$notice instanceof PayloadFields || null === $change) {
            return null;
        }

        $task = $this->tasks->numberOf($request->project, $change);

        if (null === $task) {
            throw TaskNotHandedOver::noTask($request->number);
        }

        return new HandedOverTask($request->project, $task, OutcomeCause::ReviewCycles, $change, $notice->text('head') ?? '');
    }

    private function limitNoticeOf(ReworkRequest $request): ?PayloadFields
    {
        $notice = null;
        $number = (string) $request->number;

        foreach ($this->ledger->readOfKindsMentioning(new Mentions('"number":'.json_encode($number, JSON_THROW_ON_ERROR)), LedgerEventKind::TaskNeedsPerson) as $recorded) {
            $fields = PayloadFields::of($recorded);

            if ($request->project === $fields->text('project') && $number === $fields->text('number')) {
                $notice = $fields;
            }
        }

        return $notice;
    }
}
