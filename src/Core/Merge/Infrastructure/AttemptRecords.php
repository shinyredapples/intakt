<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Domain\AttemptOpening;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Domain\LandingIdentity;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLanding;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Review\Contract\LandingCatchUps;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

// Run inside LandingSlots::inTurnOf, so the attempt, its ledger line and the job that finishes it commit together.
final readonly class AttemptRecords
{
    // A push takes seconds, so the first look after this wait usually finds main moved instead of a push still running.
    private const int FIRST_LOOK_AFTER_MILLISECONDS = 10_000;

    public function __construct(
        private LandingAttempts $attempts,
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingCatchUps $catchUps,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
    ) {
    }

    // True only when no earlier push may still arrive. The finishing job is queued before the push and not after it, because a worker killed in between must leave somebody who reads main back; a new turn on an open attempt queues another, because the first one may have given up already, and two of them finish a landing once.
    public function open(Land $land, BranchMerge $landing): bool
    {
        $sentByRound = $this->slots->sentByRoundOf($land->project, $land->change, $land->head);
        $opening = $this->attempts->open(new LandingAttempt($land->project, $land->change, $landing->head, $landing->main, $landing->branch, $landing->mainBranch, LandingIdentity::App, $land->turn, $this->clock->now(), sentByRound: $sentByRound));
        if (AttemptOpening::Started === $opening) {
            $this->turns->record(LedgerEventKind::LandingAttempted, $land->project, ['change' => $land->change, 'head' => $landing->head, 'main' => $landing->main, 'identity' => LandingIdentity::App->value]);
        }

        if (AttemptOpening::Known !== $opening) {
            $this->commands->dispatch(new FinishLanding($land->project, $land->change, $landing->head, $landing->main), [new DelayStamp(self::FIRST_LOOK_AFTER_MILLISECONDS)]);
        }

        return AttemptOpening::Started === $opening;
    }

    // Announced by the job that settled the attempt and only by it, because the landing job and the finishing job can both read that main landed.
    public function settle(LandingAttempt $attempt, MainStanding $outcome): void
    {
        $at = $this->clock->now();
        if (!$this->attempts->settle($attempt, $outcome, $at) || MainStanding::Landed !== $outcome) {
            return;
        }

        $this->turns->record(LedgerEventKind::HeadLanded, $attempt->project, ['change' => $attempt->change, 'head' => $attempt->head, 'main' => $attempt->main, 'identity' => $attempt->identity->value]);
        $landed = new ChangeLanded($attempt->project, $attempt->change, $this->turns->reviewedHeadOf($attempt), $at, $attempt->sentByRound);
        // Here and not from the queued message, because a due catch-up must commit or roll back with the landing it belongs to.
        $this->catchUps->recordDue($landed, $attempt->landing());
        $this->commands->dispatch($landed);
    }
}
