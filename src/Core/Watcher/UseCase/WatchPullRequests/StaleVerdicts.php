<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\HeadIdentity;
use Intakt\Core\Review\Contract\IdentityAtHead;
use Intakt\Core\Review\Contract\IdentityField;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\ReviewTokensOnHead;
use Intakt\Core\Review\Contract\RoundsOnHead;
use Intakt\Core\Review\Contract\RoundVerdicts;
use Intakt\Core\Review\Contract\Standing;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Core\Review\Contract\VerdictStanding;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenFindingsStillBeingWritten;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use LogicException;
use ReflectionClass;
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
        private OpenFindingsWrites $ownWrites,
    ) {
    }

    public function noteMovedHead(WatchedProject $project, OpenChange $open, WatchedTask $task): void
    {
        foreach ($this->rounds->openRoundsBefore($project->name, $open) as $round) {
            $this->check($round, $project->startAt($open, $task, $round->labels()));
        }
    }

    // The round on the unchanged head itself, because an approval counts only for the exact head and pull request text it was given on, and the task Review records holds that text; withdrawn like a refused head's, so the forge loses the approval and the head is reviewed again. The open findings section that approval wrote itself is no edit (issue #6155), or every split approval would withdraw itself; neither is one an earlier round of the head wrote (issue #6179). Any other term that changed at the same head is left as before.
    public function noteRewrittenText(WatchedProject $project, OpenChange $open, WatchedTask $task): void
    {
        $round = $this->rounds->roundAt($project->name, $open);
        if (!$round instanceof StartedRound || $round->isStale() || $round->withdrawalWasRequested()) {
            return;
        }

        if (!$this->hasAnotherTask($round, $project->startAt($open, $task, $round->labels()))) {
            return;
        }

        foreach ($this->tasksBeforeOwnSection($round, $project, $task) as $reviewed) {
            if (!$this->hasAnotherTask($round, $project->startAt($open, $reviewed, $round->labels()))) {
                return;
            }
        }

        $this->rounds->oweWithdrawalOnce($round, WithdrawalCause::TextRewritten, $this->ledger->verdictsStale(...));
        $this->withdrawOwed($project, $open);
    }

    // The text a fresh round of the head starts on, with no record left of a section written before it was read, because a person can have taken that section out since and would pass for Intakt when they paste it back. A record found after the read may be of a write before or after it, so the text is read again; only a read after which none is found is older than every write recorded later. Read twice at most, because a tick has a time budget; the head then waits, as it does while one of the rounds is being published.
    /**
     * @throws OpenFindingsStillBeingWritten
     */
    public function readForAFreshRound(WatchedProject $project, OpenChange $open, WatchedTask $task): WatchedTask
    {
        foreach ([$task, $project->taskAt($open)] as $read) {
            new ReflectionClass(WatchedTask::class)->initializeLazyObject($read);

            if (!$this->forgotWritesOn($project, $open)) {
                return $read;
            }
        }

        throw new OpenFindingsStillBeingWritten();
    }

    // Only the round on the refused head itself, because no identity tells Review that a head stopped booting or that its CI turned red (a round started by age, or a rerun); the rounds of earlier heads booted, so the moved-head check judges them. It reads no repository, because it runs before that check and must owe the withdrawal even when that check then fails. It only owes the withdrawal, so the settling can send it and still hand a failed boot back when Review refuses it.
    public function noteRefusedHead(WatchedProject $project, HeadDecision $decision): void
    {
        $round = $decision->goesBack() ? $this->rounds->roundAt($project->name, $decision->change) : null;

        if ($round instanceof StartedRound && !$round->withdrawalWasRequested()) {
            $this->rounds->oweWithdrawalOnce($round, $this->causeOf($decision), $this->ledger->verdictsStale(...));
        }
    }

    // Sent on every settling of the pull request until Review takes it, whatever the head's next boot says, because only Review withdraws an approval already on the forge; a refusal throws, so the head stays due.
    public function withdrawOwed(WatchedProject $project, OpenChange $change): void
    {
        foreach ($this->rounds->owingWithdrawal($project->name, $change) as $round) {
            $this->withdraw($round);
            $this->rounds->withdrawn($round);
        }
    }

    private function hasAnotherTask(StartedRound $round, StartReviewAtHead $start): bool
    {
        return in_array(IdentityField::TaskRevision, $this->standingOf($round, $start)->changed, true);
    }

    // The task as it was before each write of Intakt's that left the description byte for byte as it is now, none when a person edited it since. The markers prove nothing, because a person can write between them, so only the forge's record of its write counts; the title is the present one, so an edited title still withdraws. While a round is still being published the forge answers with a wait, which is left to the head's back-off, because an answer now could keep the approval on a person's text or withdraw it for Intakt's own.
    /**
     * @return iterable<WatchedTask>
     *
     * @throws OpenFindingsStillBeingWritten
     */
    private function tasksBeforeOwnSection(StartedRound $round, WatchedProject $project, WatchedTask $task): iterable
    {
        $published = $task->published;
        if (!$published instanceof ChangeText) {
            return;
        }

        foreach ($this->tokensOnTheHeadOf($round) as $token) {
            $before = $this->ownWrites->descriptionBefore($token, $published->body);
            if (null !== $before) {
                yield $project->taskOf(new ChangeText($published->title, $before));
            }
        }
    }

    // The earlier rounds asked for only when the round's own write does not explain the text, because an earlier round writes its section again when it asks the owner late; a write from before this round is no longer recorded (readForAFreshRound()). Asked of Review, because the Watcher keeps no more than one started round of a head.
    /**
     * @return iterable<string>
     */
    private function tokensOnTheHeadOf(StartedRound $round): iterable
    {
        yield $round->roundId();

        foreach ($this->ask(new RoundsOnHead($round->project(), $round->change(), new CommitId($round->head())), ReviewTokensOnHead::class)->earlierThan($round->roundId()) as $earlier) {
            yield $earlier->value;
        }
    }

    private function forgotWritesOn(WatchedProject $project, OpenChange $open): bool
    {
        $forgot = false;
        foreach ($this->ask(new RoundsOnHead($project->name, $open->id->value, $open->head), ReviewTokensOnHead::class)->tokens as $token) {
            $forgot = $this->ownWrites->forget($token->value) || $forgot;
        }

        return $forgot;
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
        if (Standing::Stale === $this->standingOf($round, $start)->standing) {
            $this->rounds->markStaleOnce($round, $this->ledger->verdictsStale(...));
        }
    }

    private function standingOf(StartedRound $round, StartReviewAtHead $start): VerdictStanding
    {
        $current = $this->ask(new IdentityAtHead($start, new CommitId($round->head())), HeadIdentity::class);

        return $this->ask(new VerdictsOfRound($round->roundId(), $current->identity, $current->move), RoundVerdicts::class)->standing;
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
