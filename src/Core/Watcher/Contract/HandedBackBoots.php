<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// Read from the watcher's own lines, because a head handed back for a failed boot leaves the pending queue, and its line is all that still says why it waits.
final readonly class HandedBackBoots
{
    // Each ends the hand-backs before it. The lane's hand-overs too, because a head has one newest hand-over, and two that stand would overwrite each other's status on every pass.
    private const array ENDINGS = [LedgerEventKind::RoundQueued, LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver, LedgerEventKind::HeadSplitRequested];

    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // The first hand-back since the head last had a round, another hand-over, red CI or a promised retry, because a comment makes the forge list the pull request again: a head booted again may word its failure otherwise, and a reason that changed would get a comment, and a listing, each time.
    public function of(string $project, string $change, string $head): ?HandedBackBoot
    {
        $asked = [$project, ChangeAddress::canonical($change), $head];
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadRed, WatcherLineSubject::of($project, $change));

        // One indexed row first, because every open pull request is asked for on every pass and nearly none is handed back.
        if (!$newest instanceof RecordedEvent || $asked !== $this->headNamedBy($newest) || !HandedBackBoot::isRecordedBy($newest)) {
            return null;
        }

        $handedBack = $this->firstStandingHandBackOf($asked, new Mentions($head));

        return $handedBack instanceof RecordedEvent ? new HandedBackBoot(PayloadFields::of($handedBack)->text('reason') ?? '', $handedBack->recordedAt) : null;
    }

    /**
     * @return array{?string, string, ?string}
     */
    private function headNamedBy(RecordedEvent $line): array
    {
        $fields = PayloadFields::of($line);

        return [$fields->text('project'), ChangeAddress::canonical($fields->text('change') ?? ''), $fields->text('head')];
    }

    /**
     * @param array{string, string, string} $asked
     */
    private function firstStandingHandBackOf(array $asked, Mentions $head): ?RecordedEvent
    {
        $handedBack = null;
        foreach ($this->ledger->readOfKindsMentioning($head, LedgerEventKind::HeadRed, ...self::ENDINGS) as $line) {
            if ($asked === $this->headNamedBy($line)) {
                $handedBack = HandedBackBoot::isRecordedBy($line) ? $handedBack ?? $line : null;
            }
        }

        return $handedBack;
    }
}
