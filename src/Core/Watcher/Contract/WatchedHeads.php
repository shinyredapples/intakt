<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// Read from the watcher's own lines, because the watch tick writes what CI said of a pull request's head only there.
final readonly class WatchedHeads
{
    // Only these, because they alone tell what CI said (still running, red, or green enough to queue a round), while a failed read or a hand-over says nothing of CI.
    private const array CI_LINES = [LedgerEventKind::HeadPending, LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued];

    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Only the newest CI line counts, picked by append order, because a pending or queued line written in the red line's second still replaces it. It must come after the round's own start line in append order, because the ledger keeps a line's time to the second, so only that order tells a red line from just before the opening from one just after it in the same second. A round without its start line (the opening writes it in the round's own transaction) cannot be placed, so it keeps its publication's status.
    public function isRedSince(string $project, string $change, string $round): bool
    {
        return $this->redAfter(ChangeMentions::of($project, $change), $round, fn (RecordedEvent $line): bool => $this->counts($line, $project, $change));
    }

    // Only the listed head's CI lines count, because a head listed again is not red for the red CI of the head listed between.
    public function isListedHeadRedSince(ListedHead $listed, string $round): bool
    {
        return $this->redAfter(ChangeMentions::of($listed->project, $listed->change), $round, fn (RecordedEvent $line): bool => $this->counts($line, $listed->project, $listed->change)
            && (LedgerEventKind::ReviewStarted === $line->event->kind || $listed->head === PayloadFields::of($line)->text('head')));
    }

    // Pending while the head's newest CI line says its CI had not finished; red while it says CI failed, or was cancelled with no newer run, which makes a head red too (docs/design/05-architecture/08-merge.md#waiting-for-ci). Null for any other line: a wait for the head's commit or a head that did not boot is no CI result. No line says that CI turned green, so a caller asks OwedReads too.
    public function newestCiOn(ListedHead $listed): ?NewestCi
    {
        $newest = $this->newestCiLineOn($listed);

        if (!$newest instanceof RecordedEvent) {
            return null;
        }

        $cause = PayloadFields::of($newest)->text('cause');

        return match (true) {
            LedgerEventKind::HeadPending === $newest->event->kind && HeadPendingCause::HeadNotFetched->value !== $cause => NewestCi::Pending,
            LedgerEventKind::HeadRed === $newest->event->kind && (PayloadFields::of($newest)->lacks('cause') || RedCiCause::CiCancelled->value === $cause) => NewestCi::Red,
            default => null,
        };
    }

    // The owner's decision that stands for this head, or null. The newest line decides, because the watcher appends one only when it overrides the one before; a line without its time is an older release's approval of one round and decides nothing about the head.
    public function ownerDecisionOn(ListedHead $listed): ?OwnerHeadDecision
    {
        return $this->standingIn($this->headLinesOf($listed, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead));
    }

    // The round whose owner findings are open at this head, or null. The newest publication line of the head decides, so a later round, or a withdrawal, of the same head replaces the one before. The owner's standing approval of the head settles every round of it, also one published later, because no review voids it; a send-back leaves the findings open. An older release's approval names its round, and settles only that one, after its publication line in append order.
    public function ownerFindingsOpenAt(string $project, string $change, string $head): ?string
    {
        $lines = $this->headLinesOf(new ListedHead($project, $change, $head), LedgerEventKind::OwnerFindingsPublished, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead);

        if (OwnerDecisionKind::Approval === $this->standingIn($lines)?->kind) {
            return null;
        }

        return array_reduce($lines, fn (?string $open, RecordedEvent $line): ?string => $this->awaitedAfter($line, $open));
    }

    // The owner's ask for this head, or null when none was recorded. The first ask of the head decides, because a later round of the head records none. The owner's standing decision on the head answers it, also one given before the ask; an older release's approval answers it only when it names the ask's round and comes after the ask in append order.
    public function protectedAskAt(string $project, string $change, string $head): ?ProtectedAsk
    {
        $lines = $this->headLinesOf(new ListedHead($project, $change, $head), LedgerEventKind::OwnerAsked, LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead);
        $round = null;
        $approved = false;

        foreach ($lines as $line) {
            $named = PayloadFields::of($line)->text('round');
            if (LedgerEventKind::OwnerAsked === $line->event->kind) {
                $round ??= $named;
            }

            $approved = $approved || (LedgerEventKind::OwnerApprovedHead === $line->event->kind && null !== $round && $round === $named);
        }

        return null === $round ? null : new ProtectedAsk($round, match ($this->standingIn($lines)?->kind) {
            OwnerDecisionKind::Approval => ProtectedAskState::Approved,
            OwnerDecisionKind::Changes => ProtectedAskState::SentBack,
            null => $approved ? ProtectedAskState::Approved : ProtectedAskState::Open,
        });
    }

    // Found by the head and in append order, because an ask and an approval write the pull request's address with different escaping, and only few lines name one head.
    /**
     * @return list<RecordedEvent>
     */
    private function headLinesOf(ListedHead $listed, LedgerEventKind ...$kinds): array
    {
        $lines = $this->ledger->readOfKindsMentioning(new Mentions($listed->head), ...$kinds);

        return array_values(array_filter([...$lines], fn (RecordedEvent $line): bool => $this->names($line, $listed->project, $listed->change) && $listed->head === PayloadFields::of($line)->text('head')));
    }

    /**
     * @param list<RecordedEvent> $lines
     */
    private function standingIn(array $lines): ?OwnerHeadDecision
    {
        return array_last(array_filter(array_map($this->decisionIn(...), $lines)));
    }

    private function decisionIn(RecordedEvent $line): ?OwnerHeadDecision
    {
        $kind = match ($line->event->kind) {
            LedgerEventKind::OwnerApprovedHead => OwnerDecisionKind::Approval,
            LedgerEventKind::OwnerSentBackHead => OwnerDecisionKind::Changes,
            default => null,
        };
        $fields = PayloadFields::of($line);
        $decided = DateTimeImmutable::createFromFormat(DATE_ATOM, $fields->text('decided_at') ?? '');

        return null === $kind || false === $decided ? null : new OwnerHeadDecision($kind, $decided, $fields->text('note') ?? '');
    }

    private function newestCiLineOn(ListedHead $listed): ?RecordedEvent
    {
        $newest = null;

        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($listed->project, $listed->change), ...self::CI_LINES) as $line) {
            if ($this->names($line, $listed->project, $listed->change) && $listed->head === PayloadFields::of($line)->text('head')) {
                $newest = $line;
            }
        }

        return $newest;
    }


    // A failed boot is left out before the newest line is taken, because a red line with a cause is a head that failed to boot: no CI result, so it neither is red CI nor replaces the red CI before it.
    private function counts(RecordedEvent $line, string $project, string $change): bool
    {
        return $this->names($line, $project, $change) && !$this->isFailedBoot($line);
    }

    private function names(RecordedEvent $line, string $project, string $change): bool
    {
        $payload = PayloadFields::of($line);
        $named = $payload->text('change');

        return $project === $payload->text('project') && null !== $named && ChangeAddress::sameChange($named, $change);
    }

    private function isFailedBoot(RecordedEvent $line): bool
    {
        return LedgerEventKind::HeadRed === $line->event->kind && !PayloadFields::of($line)->lacks('cause');
    }

    /**
     * @param Closure(RecordedEvent): bool $counts
     */
    private function redAfter(Mentions $mentions, string $round, Closure $counts): bool
    {
        $opened = false;
        $red = false;

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ReviewStarted, ...self::CI_LINES) as $line) {
            if (!$counts($line)) {
                continue;
            }

            if (LedgerEventKind::ReviewStarted === $line->event->kind) {
                $opened = $opened || $round === PayloadFields::of($line)->text('round');

                continue;
            }

            $red = $opened && LedgerEventKind::HeadRed === $line->event->kind;
        }

        return $red;
    }

    private function awaitedAfter(RecordedEvent $line, ?string $open): ?string
    {
        $payload = PayloadFields::of($line);
        $round = $payload->text('round');

        return match ($line->event->kind) {
            LedgerEventKind::OwnerFindingsPublished => 'open' === $payload->text('findings') ? $round : null,
            LedgerEventKind::OwnerApprovedHead => $round === $open ? null : $open,
            default => $open,
        };
    }
}
