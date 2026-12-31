<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Domain\CiLine;

// Apart from WatchedHeads, because its readers ask about heads the owner was asked about, where an older red or pending line says nothing any more.
final readonly class CiOfAskedHeads
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Only the lines after a request at the end, because that request goes out on green CI alone and no line says that a rerun turned CI green; one a verdict raised says nothing of CI. One read of both, because only their place in the ledger orders them.
    public function newestSinceItWasReady(ListedHead $listed): ?NewestCi
    {
        $newest = null;

        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($listed->project, $listed->change), LedgerEventKind::OwnerAsked, LedgerEventKind::HeadPending, LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued) as $line) {
            if ($this->names($line, $listed)) {
                $newest = $this->newestAfter($line, $newest);
            }
        }

        return CiLine::says($newest);
    }

    private function names(RecordedEvent $line, ListedHead $listed): bool
    {
        $fields = PayloadFields::of($line);

        return $listed->project === $fields->text('project') && $listed->head === $fields->text('head') && ChangeAddress::sameChange($fields->text('change') ?? '', $listed->change);
    }

    private function newestAfter(RecordedEvent $line, ?RecordedEvent $before): ?RecordedEvent
    {
        $fields = PayloadFields::of($line);

        return match (true) {
            LedgerEventKind::OwnerAsked !== $line->event->kind => $line,
            !$fields->lacks('round') && $fields->lacks('need') => null,
            default => $before,
        };
    }
}
