<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Counted from the accepted decisions alone, because a refusal starts no run; every row carries the request's key as subject, so a count reads only this pull request's rows, and the decoded fields still decide.
final readonly class ReworkRuns
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function countOf(ReworkRequest $request): int
    {
        $runs = 0;

        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::ReworkAccepted, $request->key()) as $recorded) {
            $payload = PayloadFields::of($recorded);

            if ($request->project === $payload->text('project') && (string) $request->number === $payload->text('number')) {
                ++$runs;
            }
        }

        return $runs;
    }

    /**
     * @throws ReworkNotDecided
     */
    public function recordAccepted(ReworkRequest $request, OpenChange $change, int $run): void
    {
        $this->append(LedgerEventKind::ReworkAccepted, $request, [...$this->changeFields($change), 'run' => (string) $run]);
    }

    /**
     * @throws ReworkNotDecided
     */
    public function recordRefused(ReworkRequest $request, ?OpenChange $change, ReworkRefusal $refusal): void
    {
        $this->append(LedgerEventKind::ReworkRefused, $request, [...$this->changeFields($change), 'reason' => $refusal->value]);
    }

    // Once per pull request, because every later refusal at the limit would otherwise tell the owner the same thing again.
    /**
     * @throws ReworkNotDecided
     */
    public function recordNeedsPersonOnce(ReworkRequest $request, OpenChange $change, int $runs): void
    {
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::TaskNeedsPerson, $request->key()) instanceof RecordedEvent) {
            return;
        }

        $this->append(LedgerEventKind::TaskNeedsPerson, $request, [...$this->changeFields($change), 'runs' => (string) $runs, 'cause' => ReworkRefusal::RunLimitReached->value]);
    }

    /**
     * @return array{change: ?string, head: ?string}
     */
    private function changeFields(?OpenChange $change): array
    {
        return ['change' => $change?->id->value, 'head' => $change?->head->hash];
    }

    /**
     * @param array<string, ?string> $fields
     *
     * @throws ReworkNotDecided
     */
    private function append(LedgerEventKind $kind, ReworkRequest $request, array $fields): void
    {
        $payload = json_encode(['project' => $request->project, 'number' => (string) $request->number, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $request->key()));

        if (!$appended->succeeded()) {
            throw ReworkNotDecided::notRecorded($request, $appended->failure ?? 'no reason given');
        }
    }
}
