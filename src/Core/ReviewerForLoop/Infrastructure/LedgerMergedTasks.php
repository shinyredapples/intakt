<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\MergedTask;
use Intakt\Core\ReviewerForLoop\Domain\MergedTasks;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PullRequestStates;

// The tasks whose first merge falls in the week, so every task is counted in one week only, however many pull requests it took.
final readonly class LedgerMergedTasks
{
    public function __construct(
        private Ledger $ledger,
        private PullRequestStates $forge,
        private LedgerMergeCycles $cycles,
        private LedgerBuildTokens $buildTokens,
        private LedgerCallTokens $callTokens,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, Week $week): MergedTasks
    {
        $opened = $this->openedBefore($project, $week);
        $found = $this->readFromTheForge($project, $opened);
        $merges = array_filter($this->firstMerges($found), $week->holds(...));
        $notFound = count($opened) - count($found);

        if ([] === $merges) {
            return new MergedTasks([], $notFound);
        }

        $pulls = array_values(array_filter($opened, static fn (OpenedPullRequest $pull): bool => isset($merges[$pull->task])));
        $cycles = $this->cycles->of($project, $pulls, $merges);
        $tokens = $this->tokensOf($project, $pulls, $week);

        return new MergedTasks(array_map(static fn (int $task): MergedTask => new MergedTask($task, $cycles[$task], $tokens[$task]), array_keys($merges)), $notFound);
    }

    // Only pull requests a build here opened, because the lane also holds the loop's; the newest row names the task, as TaskOfChange reads it.
    /**
     * @return list<OpenedPullRequest>
     */
    private function openedBefore(string $project, Week $week): array
    {
        $opened = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(sprintf('"step":"%s"', BuildStep::PullRequest->value)), LedgerEventKind::BuildStepEnded) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $task = $fields->text('task') ?? '';
            $change = ChangeAddress::canonical(trim($fields->text('change') ?? ''));

            if ($project !== $fields->text('project') || BuildStepOutcome::Passed->value !== $fields->text('outcome') || 1 !== preg_match('/^[1-9]\d*$/D', $task) || '' === $change || !$week->endsAfter($recorded->recordedAt)) {
                continue;
            }

            $opened[$change] = new OpenedPullRequest($change, (int) $task, $opened[$change]->openedAt ?? $recorded->recordedAt);
        }

        return array_values($opened);
    }

    // Without a pull request the project's repository does not hold, because a project pointed at another repository keeps its older rows and they must not end the report.
    /**
     * @param list<OpenedPullRequest> $opened
     *
     * @return list<OpenedPullRequest>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function readFromTheForge(string $project, array $opened): array
    {
        $found = [];

        foreach ($opened as $pull) {
            try {
                $found[] = $pull->mergedOn($this->forge->mergedAt($project, new ChangeId($pull->change)));
            } catch (ChangeNotFound) {
                continue;
            }
        }

        return $found;
    }

    /**
     * @param list<OpenedPullRequest> $pulls
     *
     * @return array<int, DateTimeImmutable>
     */
    private function firstMerges(array $pulls): array
    {
        $first = [];

        foreach ($pulls as $pull) {
            if ($pull->mergedAt instanceof DateTimeImmutable) {
                $first[$pull->task] = min($first[$pull->task] ?? $pull->mergedAt, $pull->mergedAt);
            }
        }

        return $first;
    }

    /**
     * @param list<OpenedPullRequest> $pulls
     *
     * @return array<int, TaskTokens>
     */
    private function tokensOf(string $project, array $pulls, Week $week): array
    {
        $taskOfChange = array_column($pulls, 'task', 'change');
        $calls = $this->callTokens->of($project, $taskOfChange, $week);
        $spent = [];

        foreach ($this->buildTokens->of($project, array_values(array_unique($taskOfChange)), $week) as $task => $tokens) {
            $spent[$task] = $tokens->plus($calls[$task]);
        }

        return $spent;
    }
}
