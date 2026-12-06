<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Domain;

use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Plugin\GitHubWorkSource\Contract\WorkLabels;

// Eligible, then ready, then ordered, because docs/design/05-architecture/03-choosing-work.md fixes that sequence.
final readonly class IntakeRules
{
    public function __construct(
        private string $eligibilityLabel,
        private UmbrellaTasks $umbrellas = new UmbrellaTasks(),
    ) {
    }

    // Only these items can steer the queue, so only their history is worth a read: a task candidate, a pull request whose closing keywords reorder or release tasks, and a pull request a candidate waits for, because one left unread would pass for an outsider's and the wait would be dropped.
    /**
     * @param list<QueuedIssue> $items
     *
     * @return list<QueuedIssue>
     */
    public function itemsNeedingHistory(array $items): array
    {
        $candidates = array_filter($items, $this->isCandidate(...));
        $waited = array_merge([], ...array_map(static fn (QueuedIssue $task): array => $task->waitsFor(), $candidates));

        return array_values(array_filter($items, fn (QueuedIssue $item): bool => $this->isCandidate($item) || $this->steersAsPullRequest($item, $waited)));
    }

    // The failures hold every task of the project that failed for good, open or closed, because a closed failure still holds its dependents.
    /**
     * @param list<QueuedIssue>  $items
     * @param array<int, string> $failures
     */
    public function planOf(array $items, array $failures): IntakePlan
    {
        $open = $this->byNumber($items);
        $closingPullRequests = $this->closingPullRequestsOf($items);
        $pullRequests = array_map(static fn (array $closing): int => $closing[0], $closingPullRequests);

        $ready = [];
        $held = [];
        $dependsOn = [];
        foreach (array_filter($items, $this->isEligible(...)) as $task) {
            $reason = $this->holdReason($task, $open, $failures);
            if (null === $reason) {
                $ready[] = $task;
                $dependsOn[$task->number()] = $this->targetsOf($task, $open);

                continue;
            }

            $held[] = new HeldIssue($task, $reason);
        }

        $waiting = WaitingTasks::behind([...$ready, ...array_map(static fn (HeldIssue $held): QueuedIssue => $held->issue, $held)], fn (QueuedIssue $task, int $number): array => array_values(array_diff($this->resolved($task, $number, $open[$number] ?? null), [$task->number()])));
        $ready = QueueOrder::of($ready, array_map(static fn (int $pullRequest): OpenPullRequestWork => OpenPullRequestWork::Other, $pullRequests), $waiting);

        $openPullRequests = array_map(static fn (QueuedIssue $item): int => $item->number(), array_values(array_filter($items, static fn (QueuedIssue $item): bool => $item->isPullRequest())));

        $unlabeled = array_values(array_filter($items, fn (QueuedIssue $item): bool => !$item->isPullRequest() && !$item->hasLabel($this->eligibilityLabel)));

        return new IntakePlan($ready, $held, $pullRequests, $dependsOn, $openPullRequests, $closingPullRequests, array_keys($open), $unlabeled, $this->eligibilityLabel);
    }

    private function isCandidate(QueuedIssue $item): bool
    {
        return !$item->isPullRequest() && $item->hasLabel($this->eligibilityLabel) && !$item->hasLabel(WorkLabels::IDEA);
    }

    /**
     * @param list<int> $waited
     */
    private function steersAsPullRequest(QueuedIssue $item, array $waited): bool
    {
        return $item->isPullRequest() && ([] !== $item->closedBy() || in_array($item->number(), $waited, true));
    }

    /**
     * @param list<QueuedIssue> $items
     *
     * @return array<int, QueuedIssue>
     */
    private function byNumber(array $items): array
    {
        $open = [];
        foreach ($items as $item) {
            $open[$item->number()] = $item;
        }

        return $open;
    }

    // Every open pull request that closes each task, lowest first, and only those whose author and last editor have write access, because anyone can open one that says `Fixes #n` and would move that task ahead. All of them are kept, because the lowest may lose that access before the task is queued, and the next one is then the task's pull request.
    /**
     * @param list<QueuedIssue> $items
     *
     * @return array<int, non-empty-list<int>>
     */
    private function closingPullRequestsOf(array $items): array
    {
        $closing = [];
        foreach (array_filter($items, $this->isTrustedPullRequest(...)) as $pullRequest) {
            foreach ($pullRequest->closedBy() as $number) {
                $closing[$number][] = $pullRequest->number();
            }
        }

        return array_map(static function (array $numbers): array {
            sort($numbers);

            return $numbers;
        }, $closing);
    }

    private function isTrustedPullRequest(QueuedIssue $item): bool
    {
        return $item->isPullRequest() && $item->isTrusted();
    }

    private function isEligible(QueuedIssue $item): bool
    {
        return $this->isCandidate($item) && $item->hasVouchedLabel($this->eligibilityLabel) && $item->isTrusted();
    }

    /**
     * @param array<int, QueuedIssue> $open
     * @param array<int, string>      $failures
     */
    private function holdReason(QueuedIssue $task, array $open, array $failures): ?string
    {
        // Held, not left out, so the queue shows why the task stays open; first, because no other reason ever releases an umbrella.
        if ($this->umbrellas->contains($task->number())) {
            return 'split into parts, which are built in its place';
        }

        if (isset($failures[$task->number()])) {
            return 'failed for good: '.$failures[$task->number()];
        }

        // A wait Intakt cannot read holds the task, because building it before its base costs more than asking for the line in the usual form.
        if ([] !== $task->unreadableWaits()) {
            return 'unreadable wait: '.implode(', ', array_map(static fn (string $line): string => '"'.$line.'"', $task->unreadableWaits()));
        }

        $targets = $this->targetsOf($task, $open);
        $failed = array_find($targets, static fn (int $target): bool => isset($failures[$target]));
        if (null !== $failed) {
            return sprintf('depends on #%d, which failed for good: %s', $failed, $failures[$failed]);
        }

        // A number the listing does not show open counts as closed, because only a complete listing gets here.
        $waiting = array_filter($targets, static fn (int $target): bool => isset($open[$target]));

        return [] === $waiting ? null : 'waits for '.implode(', ', array_map(static fn (int $target): string => '#'.$target, $waiting));
    }

    /**
     * @param array<int, QueuedIssue> $open
     *
     * @return list<int>
     */
    private function targetsOf(QueuedIssue $task, array $open): array
    {
        $targets = [];
        foreach ($task->waitsFor() as $number) {
            $targets = [...$targets, ...$this->resolved($task, $number, $open[$number] ?? null)];
        }

        return array_values(array_unique(array_diff($targets, [$task->number()])));
    }

    // A trusted pull request stands for the tasks it closes, because the work waited for is theirs; one that closes the waiting task is its own and no wait, because the build hands over instead; anyone else's is no wait at all, because anyone can open one and hold a task with it.
    /**
     * @return list<int>
     */
    private function resolved(QueuedIssue $task, int $number, ?QueuedIssue $item): array
    {
        if ($item instanceof QueuedIssue && $item->isPullRequest() && !$item->isTrusted()) {
            return [];
        }

        if (!$item instanceof QueuedIssue || !$item->isPullRequest() || [] === $item->closedBy()) {
            return [$number];
        }

        return in_array($task->number(), $item->closedBy(), true) ? [] : $item->closedBy();
    }
}
