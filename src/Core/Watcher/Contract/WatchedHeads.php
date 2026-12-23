<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Closure;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\RedCiCause;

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

    // True while the head's newest CI line says its CI had not finished. No line says that CI turned green, so a caller that asks whether the run goes on asks OwedReads too.
    public function isCiPendingOn(ListedHead $listed): bool
    {
        $newest = $this->newestCiLineOn($listed);

        return $newest instanceof RecordedEvent && LedgerEventKind::HeadPending === $newest->event->kind && HeadPendingCause::HeadNotFetched->value !== PayloadFields::of($newest)->text('cause');
    }

    // True while the head's newest CI line says its CI failed, or was cancelled with no newer run, which makes a head red too (docs/design/05-architecture/08-merge.md#waiting-for-ci); any other cause is a head that did not boot, which is no CI result. No line says that a rerun turned green, so a caller asks OwedReads too.
    public function isCiRedOn(ListedHead $listed): bool
    {
        $newest = $this->newestCiLineOn($listed);

        return $newest instanceof RecordedEvent && LedgerEventKind::HeadRed === $newest->event->kind && (PayloadFields::of($newest)->lacks('cause') || RedCiCause::CiCancelled->value === PayloadFields::of($newest)->text('cause'));
    }

    // The round whose open owner findings still wait on the owner at this head, or null. The newest publication line of the head decides, so a later round, or a withdrawal, of the same head replaces the one before; an approval settles it only when it names that round and comes after its publication line in append order, so an approval of an earlier publication, even in the same second, settles nothing.
    public function ownerFindingsOpenAt(string $project, string $change, string $head): ?string
    {
        $open = null;

        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($project, $change), LedgerEventKind::OwnerFindingsPublished, LedgerEventKind::OwnerApprovedHead) as $line) {
            if ($this->names($line, $project, $change) && $head === PayloadFields::of($line)->text('head')) {
                $open = $this->awaitedAfter($line, $open);
            }
        }

        return $open;
    }

    // The owner's ask for this head, or null when none was recorded. The first ask of the head decides, because a later round of the head records none, and an approval settles it only when it names the ask's round and comes after the ask in append order. Found by the head, because the ask and the approval write the pull request's address with different escaping.
    public function protectedAskAt(string $project, string $change, string $head): ?ProtectedAsk
    {
        $round = null;
        $approved = false;

        foreach ($this->askLinesOf($project, $change, $head) as $line) {
            $named = PayloadFields::of($line)->text('round');
            if (LedgerEventKind::OwnerAsked === $line->event->kind) {
                $round ??= $named;
            }

            $approved = $approved || (LedgerEventKind::OwnerApprovedHead === $line->event->kind && null !== $round && $round === $named);
        }

        return null === $round ? null : new ProtectedAsk($round, $approved ? ProtectedAskState::Approved : ProtectedAskState::Open);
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

    /**
     * @return list<RecordedEvent>
     */
    private function askLinesOf(string $project, string $change, string $head): array
    {
        $lines = $this->ledger->readOfKindsMentioning(new Mentions($head), LedgerEventKind::OwnerAsked, LedgerEventKind::OwnerApprovedHead);

        return array_values(array_filter([...$lines], fn (RecordedEvent $line): bool => $this->names($line, $project, $change) && $head === PayloadFields::of($line)->text('head')));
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

        if (LedgerEventKind::OwnerApprovedHead === $line->event->kind) {
            return $round === $open ? null : $open;
        }

        return 'open' === $payload->text('findings') ? $round : null;
    }
}
