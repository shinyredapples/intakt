<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;

// The one reading of main's boot lines, because the board shows its banner from it and the watcher compares a stored result with it: two readings would let the banner and the gate disagree.
/**
 * @phpstan-type Banner array{main: FailingMain, lines: array<int, RecordedEvent>}
 * @phpstan-type Result array{pair: array{string, string, string}, reason: string|null, booted: bool, from_store: bool, line: array<int, RecordedEvent>}
 */
final readonly class FailingMains
{
    private const array KINDS = [LedgerEventKind::MainBootFailed, LedgerEventKind::BootResultComputed];

    /**
     * @return list<FailingMain>
     */
    public function in(RecordedEvents $events): array
    {
        return array_values(array_map(static fn (array $banner): FailingMain => $banner['main'], $this->banners($events)));
    }

    // The board's banner read takes only these, so its work stays with the projects whose main fails now however long main's boot history grows: per such project the failure that put its banner up, which keeps its place in the order, and its latest failure, which gives the reason, in ledger order.
    public function shownLinesOf(RecordedEvents $events): RecordedEvents
    {
        $kept = array_replace([], ...array_values(array_map(static fn (array $banner): array => $banner['lines'], $this->banners($events))));
        ksort($kept);

        return new RecordedEvents(array_values($kept));
    }

    // The pairs seen are kept here and only read below, because a map that grows with the history and is handed back from a helper would be copied on every line.
    /**
     * @return array<string, Banner>
     */
    private function banners(RecordedEvents $events): array
    {
        /** @var array<string, Banner> $failing */
        $failing = [];
        /** @var array<string, array<string, array<string, true>>> $seen */
        $seen = [];
        $at = 0;

        foreach ($events as $recorded) {
            $result = $this->resultOf($recorded, $at);
            ++$at;

            if (null === $result) {
                continue;
            }

            $failing = $this->failingAfter($failing, $result, $seen);
            [$project, $main, $tools] = $result['pair'];
            $seen[$project][$main][$tools] = true;
        }

        return $failing;
    }

    /**
     * @return Result|null
     */
    private function resultOf(RecordedEvent $recorded, int $at): ?array
    {
        // Judged by its kind before its payload is decoded, because the board walks every line of the ledger and only these kinds raise or clear a banner.
        if (!in_array($recorded->event->kind, self::KINDS, true)) {
            return null;
        }

        $payload = PayloadFields::of($recorded);
        $pair = $this->pairOf($payload);
        $reason = $this->failureReasonOf($recorded, $payload);
        $state = $this->computedStateOf($recorded, $payload);

        // A crash is no result of the pair, because the boot is tried again after its backoff, so a later booted line of the pair is still its first result.
        if (null === $pair || null === $reason && !in_array($state, ['booted', 'failed'], true)) {
            return null;
        }

        return ['pair' => $pair, 'reason' => $reason, 'booted' => 'booted' === $state, 'from_store' => $this->readFromStore($payload), 'line' => [$at => $recorded]];
    }

    /**
     * @param array<string, Banner>                             $failing
     * @param Result                                            $result
     * @param array<string, array<string, array<string, true>>> $seen
     *
     * @return array<string, Banner>
     */
    private function failingAfter(array $failing, array $result, array $seen): array
    {
        [$project, $main, $tools] = $result['pair'];

        if (null !== $result['reason']) {
            $failing[$project] = ['main' => new FailingMain($project, $main, $tools, $result['reason']), 'lines' => $this->failureLines($failing[$project] ?? null, $result['line'])];

            return $failing;
        }

        // A computed booted or failed line marks its pair as seen, but only a booted line can clear. Otherwise only a main commit or tool fingerprint the project has not booted or failed before clears it: a computed booted line of a pair already seen is a worker that lost the store, could not read the cache or finished late, not a recovery.
        if ($result['booted'] && ($result['from_store'] || !isset($seen[$project][$main][$tools]))) {
            unset($failing[$project]);
        }

        return $failing;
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

    /**
     * @param Banner|null               $banner
     * @param array<int, RecordedEvent> $line
     *
     * @return array<int, RecordedEvent>
     */
    // A failure of a project already failing keeps the line that put the banner up, because that line holds the banner's place among the projects, and replaces the latest.
    private function failureLines(?array $banner, array $line): array
    {
        return null === $banner ? $line : array_slice($banner['lines'], 0, 1, true) + $line;
    }
}
