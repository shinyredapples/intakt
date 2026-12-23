<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

// CI checks the head merged with main, so a head whose own check passed can fail only together with what main got since, and no build of the branch alone would show it (#5861).
final readonly class RedHeadBehindMain
{
    /**
     * @param array<string, array{repository: string, base: string}> $projects
     */
    public function __construct(
        private Ledger $ledger,
        private MainHead $main,
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    // The ledger before the forge and the clone, because most reworks end at the first two answers and need no fetch.
    /**
     * @param list<FailedCheck> $failedChecks
     *
     * @throws ForgeReadFailed
     */
    public function mergesMainFirst(string $project, OpenChange $change, array $failedChecks): bool
    {
        return [] !== $failedChecks && $this->passedItsOwnCheck($project, $change->head) && $this->lacksMain($project, $change);
    }

    // Through the run that pushed exactly this head, because the check's own row names no commit.
    private function passedItsOwnCheck(string $project, CommitId $head): bool
    {
        $runs = array_column(array_filter(
            $this->passedSteps($project, BuildStep::Push, $head->hash),
            static fn (array $push): bool => $head->hash === $push['head'],
        ), 'run');

        return array_any($this->passedSteps($project, BuildStep::PrePushCheck, ...$runs), static fn (array $check): bool => in_array($check['run'], $runs, true));
    }

    /**
     * @return list<array{run: string, head: ?string}>
     */
    private function passedSteps(string $project, BuildStep $step, string ...$mentioned): array
    {
        $passed = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...$mentioned), LedgerEventKind::BuildStepEnded) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $run = $fields->text('run');

            if (null !== $run && [$project, $step->value, BuildStepOutcome::Passed->value] === array_map($fields->text(...), ['project', 'step', 'outcome'])) {
                $passed[] = ['run' => $run, 'head' => $fields->text('head')];
            }
        }

        return $passed;
    }

    /**
     * @throws ForgeReadFailed
     */
    private function lacksMain(string $project, OpenChange $change): bool
    {
        $main = $this->main->branchOf($project);

        return $main instanceof ForgeBranch && !$this->mergeBaseWith($main, $project, $change)->equals($main->head);
    }

    // Against main and not the watched base, because main is what the build merges; every failure as a failed read, because a head of unknown standing must not start a run that may be the wrong one.
    /**
     * @throws ForgeReadFailed
     */
    private function mergeBaseWith(ForgeBranch $main, string $project, OpenChange $change): CommitId
    {
        $repository = $this->projects[$project]['repository'] ?? throw new ForgeReadFailed(sprintf('Whether the head holds current main could not be read: project "%s" has no watched clone.', $project));

        try {
            $base = $this->queries->dispatch(new MergeBaseAt(new ChangeSource($repository, $main->name), $change->id, $change->head))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $cause = array_first($failed->getWrappedExceptions()) ?? $failed;

            throw new ForgeReadFailed('Whether the head holds current main could not be read: '.$cause->getMessage(), previous: $cause);
        }

        return $base instanceof CommitId ? $base : throw new ForgeReadFailed('Whether the head holds current main could not be read: the clone named no merge base.');
    }
}
