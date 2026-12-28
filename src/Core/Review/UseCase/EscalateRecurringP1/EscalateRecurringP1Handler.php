<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\EscalateRecurringP1;

use Closure;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\EscalationFailed;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationRequest;
use Intakt\Core\Review\Contract\EscalationReviewed;
use Intakt\Core\Review\Contract\EscalationReviewer;
use Intakt\Core\Review\Contract\EscalationReviewFailed;
use Intakt\Core\Review\Contract\EscalationVerdict;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Domain\KeptVerdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\VerdictAlreadyKept;
use Intakt\Core\Review\Infrastructure\KeptVerdicts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\SettleRejectedFinding;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Queued from the judging's transaction and run after it, so the strong tier's call holds none of the judging's locks; a failure of the call goes to the queue, which tries the escalation again, as Intakt's own exception without the provider's message: a busy account or a rate limit is waited out, and any other failure ends parked, where the failure stamp records escalation_failed.
#[AsCommandHandler]
final readonly class EscalateRecurringP1Handler
{
    private const string LOCK_PREFIX = 'review-escalation-';

    public function __construct(
        private ReviewRounds $rounds,
        private EscalationRequests $requests,
        private KeptVerdicts $verdicts,
        private EscalationReviewer $reviewer,
        private RoundLedger $ledger,
        private EscalationsOfChange $recorded,
        private HolderReReviews $reReviews,
        private LockFactory $locks,
        private RejectedFindings $rejected,
        private DeployReviewAdmission $admission,
        private ReviewProxy $proxy,
    ) {
    }

    public function __invoke(EscalateRecurringP1 $command): void
    {
        $this->settleWhileTheKeyIsHeld($command);

        // From the ledger after the lock, so a redelivery starts it once; never for a handed-over head.
        if (EscalationOutcome::Rejected === $this->recorded->outcomeFor($command->round, $command->key) && !$this->recorded->handedOver($this->rounds->stored($command->round))) {
            $this->startReReviewUnlessHandedOver($command);
        }
    }

    // The same lock for the escalation and the record of its failure, so the two never write for one key at once.
    public static function lockNameOf(string $key): string
    {
        return self::LOCK_PREFIX.hash('sha256', $key);
    }

    // Not waited for, because Messenger brings a busy message back and it then finds the verdict the holder of the key kept, so two deliveries of one key rarely pay for two answers.
    private function settleWhileTheKeyIsHeld(EscalateRecurringP1 $command): void
    {
        $lock = $this->locks->createLock(self::lockNameOf($command->key));

        if (!$lock->acquire()) {
            $this->throwBusyUnlessHandedOver($command);

            return;
        }

        try {
            $this->settle($command);
        } finally {
            $lock->release();
        }
    }

    // A head handed over gets no retry, because its escalation records nothing whoever holds the key, and a hand-over is never taken back.
    private function throwBusyUnlessHandedOver(EscalateRecurringP1 $command): void
    {
        if (!$this->recorded->handedOver($this->rounds->stored($command->round))) {
            throw EscalationBusy::of($command->key);
        }
    }

    // Once per round and key, because what the ledger holds stands; a head handed over after its escalation was queued is not escalated.
    private function settle(EscalateRecurringP1 $command): void
    {
        if (null !== $this->recorded->recordedFor($command->round, $command->key)) {
            return;
        }

        $round = $this->rounds->stored($command->round);

        if ($this->recorded->handedOver($round)) {
            return;
        }

        $kept = $this->verdicts->ofKey($command->key);

        if ($kept instanceof KeptVerdict) {
            $this->settleOnce($round, $command, function () use ($command, $kept): void {
                $this->reuse($command, $kept);
            });

            return;
        }

        $this->review($round, $command);
    }

    private function reuse(EscalateRecurringP1 $command, KeptVerdict $kept): void
    {
        $this->ledger->escalationVerdictReused(new EscalationVerdictReused($command->round, $command->finding, $command->key, $kept->outcome, $kept->round, settledQueued: true));
    }

    // Asked again under the round's and change's locks, because the key's lock can expire during a long call.
    /**
     * @param Closure(): void $write
     */
    private function settleOnce(ReviewRound $round, EscalateRecurringP1 $command, Closure $write): void
    {
        $this->rounds->withLockedRoundAndChange($round->id(), function (ReviewRound $locked) use ($command, $write): void {
            if (null === $this->recorded->recordedFor($command->round, $command->key) && !$this->recorded->handedOver($locked)) {
                $write();
            }
        });
    }

    // Asked again and started under the round's and change's locks, because the judging writing a hand-over holds the change's lock. The deploy's admission is taken around that transaction and not inside it, so the round-start lock is released only after the re-review and its queued work have committed, and a deploy's final idle read that comes after sees them; while a deploy holds rounds back, the message comes back and starts the re-review once the drain is lifted.
    private function startReReviewUnlessHandedOver(EscalateRecurringP1 $command): void
    {
        try {
            $this->admission->startWhileOpen(fn () => $this->startReReviewUnderTheLocks($command));
        } catch (ReviewAdmissionClosed $closed) {
            throw ReReviewHeldBack::because($closed);
        }
    }

    private function startReReviewUnderTheLocks(EscalateRecurringP1 $command): void
    {
        try {
            $this->rounds->withLockedRoundAndChange(Uuid::fromString($command->round), function (ReviewRound $locked) use ($command): void {
                if (!$this->recorded->handedOver($locked)) {
                    $this->reReviews->startAfterRejectionIn($command->round);
                }
            });
        } catch (ReviewProxyUnavailable $refusal) {
            // Again, because the rollback of the transaction above took the build that the round's own check queued.
            $this->proxy->queueBuildAfter($refusal);

            throw ReReviewHeldBack::because($refusal);
        }
    }

    private function review(ReviewRound $round, EscalateRecurringP1 $command): void
    {
        $request = $this->requests->of($round, $command->finding);

        if (is_string($request)) {
            $this->failed($round, $command, $request);

            return;
        }

        try {
            $result = $this->answerOf($round, $command, $request);
        } catch (EscalationLimited|EscalationCallFailed $failure) {
            $this->rethrowUnlessHandedOver($round, $failure);

            return;
        }

        if ($result instanceof EscalationFailed) {
            $this->failed($round, $command, $result->reason);

            return;
        }

        $verdict = $result->verdict;
        $settle = EscalationOutcome::Rejected === $verdict->outcome ? $this->settlementOf($round, $command, $request->finding->withJudgeNote($verdict->reasons)) : null;
        $this->settleOnce($round, $command, function () use ($command, $verdict, $settle): void {
            $this->keep($command, $verdict, $settle);
        });
    }

    private function failed(ReviewRound $round, EscalateRecurringP1 $command, string $reason): void
    {
        $this->settleOnce($round, $command, function () use ($command, $reason): void {
            $this->ledger->escalationFailed(new EscalationReviewFailed($command->round, $command->finding, $command->key, $reason));
        });
    }

    private function answerOf(ReviewRound $round, EscalateRecurringP1 $command, EscalationRequest $request): EscalationReviewed|EscalationFailed
    {
        try {
            return $this->reviewer->review($round->project(), $round->id(), $request);
        } catch (ProviderRateLimited $limited) {
            throw EscalationLimited::untilFree($limited->retryAfterSeconds);
        } catch (VendorAccountBusy) {
            throw EscalationLimited::untilFree(null);
        } catch (ProviderFailedTransiently) {
            throw EscalationLimited::bounded();
            // Boundary: rethrows any other reviewer failure as the call's own failure, because the vendor plugin behind the contract may fail in ways the handler cannot name.
        } catch (Throwable $failure) {
            throw EscalationCallFailed::of($command->key, $failure);
        }
    }

    // Under the round's and change's locks, because a head handed over during the call gets no retry and no recorded failure.
    private function rethrowUnlessHandedOver(ReviewRound $round, EscalationLimited|EscalationCallFailed $failure): void
    {
        $handedOver = false;
        $this->rounds->withLockedRoundAndChange($round->id(), function (ReviewRound $locked) use (&$handedOver): void {
            $handedOver = $this->recorded->handedOver($locked);
        });

        if (!$handedOver) {
            throw $failure;
        }
    }

    // Read through ??, because a message serialized before the field existed comes back with it uninitialized, and a plain read would throw.
    private function settlementOf(ReviewRound $round, EscalateRecurringP1 $command, Finding $rejected): ?SettleRejectedFinding
    {
        return $this->rejected->ofEscalation($round->project(), $rejected, $command->codeHash ?? null);
    }

    // Called in one transaction under the round's lock, so a refused event takes the kept verdict back; another writer that kept the key first wins, and this round reuses its verdict. The settlement is sent only by the writer that kept the verdict, so a rejection another writer's confirmation overtook is never settled; it is queued in the keeping's transaction on the Doctrine queue, so it commits with the kept verdict and a redelivery that finds the key recorded has nothing left to send, while the store write that embeds text through a model runs in a worker.
    private function keep(EscalateRecurringP1 $command, EscalationVerdict $verdict, ?SettleRejectedFinding $settle): void
    {
        try {
            $this->verdicts->keep($command->key, $verdict, $command->round);
        } catch (VerdictAlreadyKept) {
            $winner = $this->verdicts->ofKey($command->key);
            assert($winner instanceof KeptVerdict);
            $this->reuse($command, $winner);

            return;
        }

        $this->ledger->escalationReviewed(new EscalationVerdictKept($command->round, $command->finding, $command->key, $verdict->outcome, $verdict->reasons));

        if ($settle instanceof SettleRejectedFinding) {
            $this->rejected->send($settle);
        }
    }
}
