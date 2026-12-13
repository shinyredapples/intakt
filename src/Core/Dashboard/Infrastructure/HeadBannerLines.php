<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Watcher\Contract\HeadPendingCause;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;

// The board's failure and fetch-wait banners read only these lines, so their reads stay with the pull requests they show however long the ledger's history grows (#5020).
final readonly class HeadBannerLines
{
    // Decided by the newest line's kind alone, because none of these shows a banner and a kind needs no decoding.
    private const array QUIET = [LedgerEventKind::HeadRed, ...LedgerFailingHeads::ENDED];

    // Newest first, because a pull request's newest line decides its banner and a decided one is then skipped by its subject without decoding; a line written before lines had a subject is decoded and keyed by the subject the watcher would write, so both meet.
    public function of(RecordedEvents $events): RecordedEvents
    {
        $lines = [...$events];
        /** @var array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}> $chains */
        $chains = [];

        for ($at = count($lines) - 1; $at >= 0; --$at) {
            $chains = $this->withLine($chains, $lines[$at], $at);
        }

        return new RecordedEvents($this->keptLines($lines, $chains));
    }

    /**
     * @param array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}> $chains
     *
     * @return array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}>
     */
    private function withLine(array $chains, RecordedEvent $recorded, int $at): array
    {
        $kind = $recorded->event->kind;
        $subject = $recorded->event->subject;

        if (!in_array($kind, WatcherLines::ALL, true) || $this->isDecided($chains, $subject)) {
            return $chains;
        }

        if (null !== $subject && !isset($chains[$subject]) && in_array($kind, self::QUIET, true)) {
            $chains[$subject] = $this->quiet();

            return $chains;
        }

        return $this->withDecodedLine($chains, $recorded, $at);
    }

    /**
     * @param array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}> $chains
     */
    private function isDecided(array $chains, ?string $key): bool
    {
        return null !== $key && isset($chains[$key]) && !$chains[$key]['open'];
    }

    /**
     * @return array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}
     */
    private function quiet(): array
    {
        return ['open' => false, 'wait' => false, 'head' => null, 'newest' => null, 'start' => null, 'keep' => false];
    }

    /**
     * @param array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}> $chains
     *
     * @return array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}>
     */
    private function withDecodedLine(array $chains, RecordedEvent $recorded, int $at): array
    {
        $kind = $recorded->event->kind;
        $payload = PayloadFields::of($recorded);
        $project = $payload->text('project');
        $change = $payload->text('change');

        // A line without its pull request is skipped, as the banner readers skip it, so an older line of the pull request still decides.
        if (null === $project || null === $change) {
            return $chains;
        }

        $key = WatcherLineSubject::of($project, $change);
        if (!$this->isDecided($chains, $key)) {
            $chain = isset($chains[$key]) ? $this->continued($chains[$key], $kind, $payload) : $this->started($kind, $payload);
            $chains[$key] = $this->placed($chain, $at);
        }

        return $chains;
    }

    // The same rules as LedgerFailingHeads and LedgerWaitingHeads: a pending or red read of the commit keeps a hand-over, a round or a closed pull request ends it, and any line but another fetch wait of the commit ends a wait.
    /**
     * @param array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool} $chain
     *
     * @return array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}
     */
    private function continued(array $chain, LedgerEventKind $kind, PayloadFields $payload): array
    {
        $continues = $payload->text('head') === $chain['head'] && ($chain['wait'] ? $this->notFetched($kind, $payload) : !in_array($kind, LedgerFailingHeads::ENDED, true));
        $handedOver = $continues && !$chain['wait'] && LedgerEventKind::HeadHandedOver === $kind;

        // Only the wait's first line and the hand-over are kept with the newest line, because the readers need nothing else of the run to render the banner.
        return ['open' => $continues && !$handedOver, 'keep' => $continues && ($chain['wait'] || $handedOver)] + $chain;
    }

    private function notFetched(LedgerEventKind $kind, PayloadFields $payload): bool
    {
        return LedgerEventKind::HeadPending === $kind && HeadPendingCause::HeadNotFetched->value === $payload->text('cause');
    }

    // A failure stays open for its hand-over and a fetch wait for its first line, each only on a known commit, because a missing head neither carries a hand-over nor continues a wait.
    /**
     * @return array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}
     */
    private function started(LedgerEventKind $kind, PayloadFields $payload): array
    {
        $head = $payload->text('head');
        $wait = $this->notFetched($kind, $payload);

        return match (true) {
            LedgerEventKind::HeadFailed === $kind, $wait => ['open' => null !== $head, 'wait' => $wait, 'head' => $head, 'keep' => true] + $this->quiet(),
            LedgerEventKind::HeadHandedOver === $kind => ['head' => $head, 'keep' => true] + $this->quiet(),
            default => $this->quiet(),
        };
    }

    /**
     * @param array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool} $chain
     *
     * @return array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}
     */
    private function placed(array $chain, int $at): array
    {
        return $chain['keep'] ? ['newest' => $chain['newest'] ?? $at, 'start' => $at, 'keep' => false] + $chain : $chain;
    }

    /**
     * @param list<RecordedEvent>                                                                                $lines
     * @param array<string, array{open: bool, wait: bool, head: ?string, newest: ?int, start: ?int, keep: bool}> $chains
     *
     * @return list<RecordedEvent>
     */
    private function keptLines(array $lines, array $chains): array
    {
        $kept = [];

        foreach ($chains as $chain) {
            if (null !== $chain['newest'] && null !== $chain['start']) {
                $kept[$chain['newest']] = true;
                $kept[$chain['start']] = true;
            }
        }

        ksort($kept);

        return array_map(static fn (int $at): RecordedEvent => $lines[$at], array_keys($kept));
    }
}
