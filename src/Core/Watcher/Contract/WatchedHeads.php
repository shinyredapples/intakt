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

// Read here, so the shape of the watcher's lines stays in the module that writes them.
final readonly class WatchedHeads
{
    // Only the lines that tell a head's CI, because a failed forge read or a hand-over says nothing about whether the red head was replaced.
    private const array CI_LINES = [
        LedgerEventKind::HeadPending,
        LedgerEventKind::HeadRed,
        LedgerEventKind::RoundQueued,
        LedgerEventKind::HeadForgotten,
    ];

    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // The newest CI line of the pull request decides, because a newer head the watcher waits for or queued supersedes the red one.
    public function isRedSince(string $project, string $change, DateTimeImmutable $since): bool
    {
        $newest = null;
        foreach ($this->ledger->readOfKindsMentioning(new Mentions('"project":'.json_encode($project, JSON_THROW_ON_ERROR)), ...self::CI_LINES) as $recorded) {
            if ($this->names($recorded, $project, $change)) {
                $newest = $recorded;
            }
        }

        return $newest instanceof RecordedEvent && LedgerEventKind::HeadRed === $newest->event->kind && $newest->recordedAt >= $since;
    }

    private function names(RecordedEvent $recorded, string $project, string $change): bool
    {
        $fields = PayloadFields::of($recorded);
        $named = $fields->text('change');

        return $project === $fields->text('project') && null !== $named && ChangeAddress::sameChange($named, $change);
    }
}
