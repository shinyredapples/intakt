<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;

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
        $opened = false;
        $red = false;

        foreach ($this->ledger->readOfKindsMentioning($this->mentionOf($change), LedgerEventKind::ReviewStarted, ...self::CI_LINES) as $line) {
            if (!$this->counts($line, $project, $change)) {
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

    // Open until a watcher line records the owner's approval of this exact head for this round, and closed once the pull request's newest CI line names another head, because the owner's approval settles only the findings of the round they were shown on the head it names, and a head pushed over has no findings left to settle. A failed boot counts here, because its line still names the head the pull request is at.
    public function ownerFindingsOpenAt(string $project, string $change, AwaitedOwnerApproval $awaited): bool
    {
        $head = $awaited->head->hash;
        $round = $awaited->round->value;
        $lines = array_values(array_filter(
            iterator_to_array($this->ledger->readOfKindsMentioning($this->mentionOf($change), LedgerEventKind::OwnerApprovedHead, ...self::CI_LINES), false),
            fn (RecordedEvent $line): bool => $this->names($line, $project, $change),
        ));
        $approvals = array_filter($lines, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerApprovedHead === $line->event->kind);
        $newestCi = array_last(array_filter($lines, static fn (RecordedEvent $line): bool => LedgerEventKind::OwnerApprovedHead !== $line->event->kind));

        return !array_any($approvals, static fn (RecordedEvent $line): bool => self::isAt($line, $head) && $round === PayloadFields::of($line)->text('round'))
            && (null === $newestCi || null === PayloadFields::of($newestCi)->text('head') || self::isAt($newestCi, $head));
    }

    // Whether a watcher line records the owner's approval of this exact head for this round, without the CI lines, for a caller whose listing holds the head: the listing is newer than any CI line, so a push away and back must not end the wait on the CI line of the head in between.
    public function ownerApproved(string $project, string $change, AwaitedOwnerApproval $awaited): bool
    {
        $head = $awaited->head->hash;
        $round = $awaited->round->value;

        return array_any(
            iterator_to_array($this->ledger->readOfKindsMentioning($this->mentionOf($change), LedgerEventKind::OwnerApprovedHead), false),
            fn (RecordedEvent $line): bool => $this->names($line, $project, $change) && self::isAt($line, $head) && $round === PayloadFields::of($line)->text('round'),
        );
    }

    // By the number alone for a pull request, as the payload stores it (slashes escaped), so every spelling of it is read and names() keeps the right ones.
    private function mentionOf(string $change): Mentions
    {
        $number = ChangeAddress::pullRequestNumber($change);

        return new Mentions(null === $number ? '"change":'.json_encode($change, JSON_THROW_ON_ERROR) : trim(json_encode('/pull/'.$number, JSON_THROW_ON_ERROR), '"'));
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

    private static function isAt(RecordedEvent $line, string $head): bool
    {
        $named = PayloadFields::of($line)->text('head');

        return null !== $named && 0 === strcasecmp($named, $head);
    }
}
