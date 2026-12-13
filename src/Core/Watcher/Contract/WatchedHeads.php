<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// Read from the watcher's own lines, because the watch tick writes what CI said of a pull request's head only there.
final readonly class WatchedHeads
{
    // Only these, because they alone tell what CI said (still running, red, or green enough to queue a round), while a failed read or a hand-over says nothing of CI.
    private const array CI_LINES = [LedgerEventKind::HeadPending, LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued];

    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Only the newest CI line counts, picked by append order, because a pending or queued line written in the red line's second still replaces it; a red line with a cause is a head that failed to boot, which is no CI result.
    public function isRedSince(string $project, string $change, DateTimeImmutable $since): bool
    {
        $newest = array_last(array_values(array_filter(
            [...$this->ledger->readOfKindsMentioning($this->mentionOf($change), ...self::CI_LINES)],
            static fn (RecordedEvent $line): bool => self::names($line, $project, $change),
        )));

        return $newest instanceof RecordedEvent
            && LedgerEventKind::HeadRed === $newest->event->kind
            && PayloadFields::of($newest)->lacks('cause')
            && $newest->recordedAt >= $since;
    }

    // By the number alone for a pull request, as the payload stores it (slashes escaped), so every spelling of it is read and names() keeps the right ones.
    private function mentionOf(string $change): Mentions
    {
        $number = ChangeAddress::pullRequestNumber($change);

        return new Mentions(null === $number ? '"change":'.json_encode($change, JSON_THROW_ON_ERROR) : trim(json_encode('/pull/'.$number, JSON_THROW_ON_ERROR), '"'));
    }

    private static function names(RecordedEvent $line, string $project, string $change): bool
    {
        $payload = PayloadFields::of($line);
        $named = $payload->text('change');

        return $project === $payload->text('project') && null !== $named && ChangeAddress::sameChange($named, $change);
    }
}
