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
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;

// Read from the pull request's limit notice, not from the decision, because a stop anywhere after the notice leaves the hand-over to a later request that may be refused for another reason first (#1572, D1).
final readonly class DueHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private TaskOfChange $tasks,
        private ConfiguredRepositories $repositories,
    ) {
    }

    // Null while the pull request has not reached its limit, because only the limit notice makes a hand-over due here. The task names the build step its notice followed, so a notice the task was built on since hands nothing over by itself.
    /**
     * @throws TaskNotHandedOver
     */
    public function of(ReworkRequest $request): ?HandedOverTask
    {
        $pullRequest = $this->pullRequestOf($request);
        $notice = $this->limitNoticeOf($request, $pullRequest);
        $change = $notice?->text('change');

        if (!$notice instanceof PayloadFields || null === $change) {
            return null;
        }

        $task = $this->tasks->numberOf($request->project, $change);

        if (null === $task) {
            throw TaskNotHandedOver::noTask($request->number);
        }

        $stopped = new HandedOverTask($request->project, $task, OutcomeCause::ReviewCycles, $change, $notice->text('head') ?? '');

        return $stopped->after($this->buildStepBeforeTheNoticeOf($request, $pullRequest, $stopped));
    }

    // The address the number has in the project's configured repository, null without one, because a notice written while the project pointed at another repository names another pull request, and its hand-over would label an unrelated issue.
    private function pullRequestOf(ReworkRequest $request): ?string
    {
        $repository = $this->repositories->nameOf($request->project);

        return null === $repository ? null : sprintf('https://github.com/%s/pull/%d', $repository, $request->number);
    }

    private function limitNoticeOf(ReworkRequest $request, ?string $pullRequest): ?PayloadFields
    {
        $notice = null;

        foreach ($this->ledger->readOfKindsMentioning(new Mentions($this->numberMentionOf($request)), LedgerEventKind::TaskNeedsPerson) as $recorded) {
            $fields = PayloadFields::of($recorded);

            if ($this->isLimitNoticeOf($request, $pullRequest, $fields)) {
                $notice = $fields;
            }
        }

        return $notice;
    }

    // In one ordered read with the notices, because only the ledger's order says which of a notice and a build step came first.
    private function buildStepBeforeTheNoticeOf(ReworkRequest $request, ?string $pullRequest, HandedOverTask $task): string
    {
        $newest = '';
        $beforeTheNotice = '';
        $mentions = new Mentions(sprintf('"task":"%d"', $task->task), $this->numberMentionOf($request));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::BuildStepEnded, LedgerEventKind::TaskNeedsPerson) as $recorded) {
            $fields = PayloadFields::of($recorded);

            if (LedgerEventKind::BuildStepEnded === $recorded->event->kind) {
                $newest = $task->isBuiltBy($fields) ? $recorded->id->toRfc4122() : $newest;
            } elseif ($this->isLimitNoticeOf($request, $pullRequest, $fields)) {
                $beforeTheNotice = $newest;
            }
        }

        return $beforeTheNotice;
    }

    private function numberMentionOf(ReworkRequest $request): string
    {
        return '"number":'.json_encode((string) $request->number, JSON_THROW_ON_ERROR);
    }

    // Any repository passes a project without a configured one, because it has no forge side the notice could disagree with.
    private function isLimitNoticeOf(ReworkRequest $request, ?string $pullRequest, PayloadFields $fields): bool
    {
        $change = $fields->text('change');

        return $request->project === $fields->text('project')
            && (string) $request->number === $fields->text('number')
            && (null === $pullRequest || (null !== $change && ChangeAddress::sameChange($change, $pullRequest)));
    }
}
