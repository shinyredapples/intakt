<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;

// The one reading of main's boot lines, because the board shows its banner from it and the watcher compares a stored result with it: two readings would let the banner and the gate disagree.
/**
 * @phpstan-type Result array{pair: array{string, string, string}, reason: string|null, booted: bool, from_store: bool}
 */
final readonly class FailingMains
{
    // Public, because the watcher writes it on main's line and this reading must know the same name.
    public const string DOWNLOAD_REFUSED = 'download_refused';

    // Public, because the watcher writes it on the line of main's first timeout and this reading must know the same name.
    public const string FIRST_TIMEOUT = 'first_timeout';

    // Public, because the board reads only these lines for its boot banner and must not name them a second time.
    public const array KINDS = [LedgerEventKind::MainBootFailed, LedgerEventKind::BootResultComputed];

    // The failing and seen maps are kept in this loop and never handed to a helper, because a map that grows with the history and is passed by value would be copied on every line.
    /**
     * @return list<FailingMain>
     */
    public function in(RecordedEvents $events): array
    {
        /** @var array<string, FailingMain> $failing */
        $failing = [];
        /** @var array<string, array<string, array<string, true>>> $seen */
        $seen = [];

        foreach ($events as $recorded) {
            $result = $this->resultOf($recorded);

            if (null === $result) {
                continue;
            }

            [$project, $main, $tools] = $result['pair'];

            if (null !== $result['reason']) {
                $failing[$project] = new FailingMain($project, $main, $tools, $result['reason']);
            } elseif ($result['booted'] && ($result['from_store'] || !isset($seen[$project][$main][$tools]))) {
                // A computed booted or failed line marks its pair as seen, but only a booted line can clear. Otherwise only a main commit or tool fingerprint the project has not booted or failed before clears it: a computed booted line of a pair already seen is a worker that lost the store, could not read the cache or finished late, not a recovery.
                unset($failing[$project]);
            }

            $seen[$project][$main][$tools] = true;
        }

        return array_values($failing);
    }

    /**
     * @return Result|null
     */
    private function resultOf(RecordedEvent $recorded): ?array
    {
        // Judged by its kind before its payload is decoded, because the board walks every line of the ledger and only these kinds raise or clear a banner.
        if (!in_array($recorded->event->kind, self::KINDS, true)) {
            return null;
        }

        $payload = PayloadFields::of($recorded);

        // No result of the pair, as a crash is none below, because main is booted again after its back-off.
        if (!$payload->lacks(self::DOWNLOAD_REFUSED) || !$payload->lacks(self::FIRST_TIMEOUT)) {
            return null;
        }

        $pair = $this->pairOf($payload);
        $reason = $this->failureReasonOf($recorded, $payload);
        $state = $this->computedStateOf($recorded, $payload);

        // A crash is no result of the pair, because the boot is tried again after its backoff, so a later booted line of the pair is still its first result.
        if (null === $pair || null === $reason && !in_array($state, ['booted', 'failed'], true)) {
            return null;
        }

        return ['pair' => $pair, 'reason' => $reason, 'booted' => 'booted' === $state, 'from_store' => $this->readFromStore($payload)];
    }

    /**
     * @return array{string, string, string}|null
     */
    private function pairOf(PayloadFields $payload): ?array
    {
        $project = $payload->text('project');
        $main = $payload->text('main');
        $tools = $payload->text('tool_fingerprint');

        if (in_array(null, [$project, $main, $tools], true)) {
            return null;
        }

        return [$project, $main, $tools];
    }

    private function failureReasonOf(RecordedEvent $recorded, PayloadFields $payload): ?string
    {
        $reason = $payload->text('reason');
        $failedFromStore = LedgerEventKind::BootResultComputed === $recorded->event->kind && $this->readFromStore($payload) && 'failed' === $payload->text('state');

        return null !== $reason && (LedgerEventKind::MainBootFailed === $recorded->event->kind || $failedFromStore) ? $reason : null;
    }

    private function computedStateOf(RecordedEvent $recorded, PayloadFields $payload): ?string
    {
        return LedgerEventKind::BootResultComputed === $recorded->event->kind ? $payload->text('state') : null;
    }

    // A result read from the store is main's current state, because only a worker that answers the gate from the stored row writes it, and only when it differs from what this reading shows.
    private function readFromStore(PayloadFields $payload): bool
    {
        return 'store' === $payload->text('read_from');
    }
}
