<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\HeadIdentity;
use Intakt\Core\Review\Contract\IdentityAtHead;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\RoundVerdicts;
use Intakt\Core\Review\Contract\Standing;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Review alone decides whether the verdicts of an earlier head still stand (T11), because it holds the round's recorded identity; the Watcher only records the answer.
final readonly class StaleVerdicts
{
    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private MessageBusInterface $commands,
        private StartedRounds $rounds,
        private WatcherLedger $ledger,
    ) {
    }

    public function noteMovedHead(WatchedProject $project, OpenChange $open, WatchedTask $task): void
    {
        foreach ($this->rounds->openRoundsBefore($project->name, $open) as $round) {
            $this->check($round, $project->startAt($open, $task, $round->labels()));
        }
    }

    // Only the round on the refused head itself, because no identity tells Review that a head stopped booting or that its CI turned red (a round started by age, or a rerun); the rounds of earlier heads booted, so the moved-head check judges them. It reads no repository, because it runs before that check and must owe the withdrawal even when that check then fails.
    public function noteRefusedHead(WatchedProject $project, HeadDecision $decision): void
    {
        $round = $decision->goesBack() ? $this->rounds->roundAt($project->name, $decision->change) : null;

        if (!$round instanceof StartedRound) {
            return;
        }

        if (!$round->withdrawalWasRequested()) {
            $this->rounds->oweWithdrawalOnce($round, $this->causeOf($decision), $this->ledger->verdictsStale(...));
        }

        $this->withdrawOwed($project, $decision->change);
    }

    // Sent on every settling of the pull request until Review takes it, whatever the head's next boot says, because only Review withdraws an approval already on the forge; a refusal throws, so the head stays due.
    public function withdrawOwed(WatchedProject $project, OpenChange $change): void
    {
        foreach ($this->rounds->owingWithdrawal($project->name, $change) as $round) {
            $this->withdraw($round);
            $this->rounds->withdrawn($round);
        }
    }

    private function causeOf(HeadDecision $decision): WithdrawalCause
    {
        return HeadAdmission::CiCancelled === $decision->admission ? WithdrawalCause::CiCancelled : WithdrawalCause::FailedCheck;
    }

    private function withdraw(StartedRound $round): void
    {
        try {
            $this->commands->dispatch(new MarkVerdictsStale($round->roundId(), $round->withdrawalCause()));
            // Boundary: rethrown with Review's own reason, because the head_failed card shows only the cause and the bus's wrapper does not say it was the withdrawal that failed.
        } catch (Throwable $refused) {
            throw VerdictsWithdrawalRefused::because($refused);
        }
    }

    private function check(StartedRound $round, StartReviewAtHead $start): void
    {
        $current = $this->ask(new IdentityAtHead($start, new CommitId($round->head())), HeadIdentity::class);
        $verdicts = $this->ask(new VerdictsOfRound($round->roundId(), $current->identity, $current->move), RoundVerdicts::class);

        if (Standing::Stale === $verdicts->standing->standing) {
            $this->rounds->markStaleOnce($round, $this->ledger->verdictsStale(...));
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $answer
     *
     * @return T
     */
    private function ask(object $query, string $answer): object
    {
        $result = $this->queries->dispatch($query)->last(HandledStamp::class)?->getResult();

        return $result instanceof $answer ? $result : throw new LogicException(sprintf('The query %s did not answer a %s.', $query::class, $answer));
    }
}
