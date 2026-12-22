<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Counted from the accepted decisions alone, because a refusal starts no run; every row about a listed pull request carries its subjectOf() as subject, so a count reads only that pull request's rows, and the decoded fields still decide.
final readonly class ReworkRuns
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // The canonical address, not the project and number, because a project pointed at another repository names another pull request under the same number; hashed, so a long address still fits the ledger's subject column.
    public static function subjectOf(OpenChange $change): string
    {
        return self::subjectOfAddress($change->id->value);
    }

    public function countOf(OpenChange $change): int
    {
        $runs = 0;

        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::ReworkAccepted, self::subjectOf($change)) as $recorded) {
            $counted = PayloadFields::of($recorded)->text('change');

            // A merge of main after a blocker is no rework run, because nothing sent the head back.
            if (null !== $counted && ChangeAddress::sameChange($counted, $change->id->value) && null === PayloadFields::of($recorded)->text('blocker_merge')) {
                ++$runs;
            }
        }

        return $runs;
    }

    /**
     * @throws ReworkNotDecided
     */
    // With the release the run spends, so that release lets no later run merge main.
    public function recordAccepted(ReworkRequest $request, OpenChange $change, ReworkDecision $accepted): void
    {
        $this->append(LedgerEventKind::ReworkAccepted, $request, [...$this->changeFields($change), 'run' => (string) $accepted->run, ...(null === $accepted->release ? [] : ['release' => $accepted->release]), ...($accepted->blockerMerge instanceof CommitId ? ['blocker_merge' => $accepted->blockerMerge->hash] : [])]);
    }

    /**
     * @throws ReworkNotDecided
     */
    public function recordRefused(ReworkRequest $request, ?OpenChange $change, ReworkRefusal $refusal): void
    {
        $this->append(LedgerEventKind::ReworkRefused, $request, [...$this->changeFields($change), 'reason' => $refusal->value]);
    }

    // One row either way, so a failed append leaves neither a refusal without its notice nor a notice without its refusal; the notice is the first refusal at the limit, once per pull request, because every later one would tell the owner the same thing again.
    /**
     * @throws ReworkNotDecided
     */
    public function recordLimitReached(ReworkRequest $request, OpenChange $change, int $runs): void
    {
        if ($this->ledger->newestOfKindAbout(LedgerEventKind::TaskNeedsPerson, self::subjectOf($change)) instanceof RecordedEvent) {
            $this->recordRefused($request, $change, ReworkRefusal::RunLimitReached);

            return;
        }

        $this->append(LedgerEventKind::TaskNeedsPerson, $request, [...$this->changeFields($change), 'reason' => ReworkRefusal::RunLimitReached->value, 'cause' => OutcomeCause::ReviewCycles->value, 'runs' => (string) $runs]);
    }

    // By address too, because a hold names its pull request by its id alone.
    public static function subjectOfAddress(string $address): string
    {
        return 'rework-'.hash('sha256', ChangeAddress::canonical($address));
    }

    /**
     * @return array{change: ?string, head: ?string}
     */
    private function changeFields(?OpenChange $change): array
    {
        return ['change' => $change?->id->value, 'head' => $change?->head->hash];
    }

    // Under the request's key when no pull request was listed, because a not_open refusal names none.
    /**
     * @param array{change: ?string, head: ?string, ...<string, string>} $fields
     *
     * @throws ReworkNotDecided
     */
    private function append(LedgerEventKind $kind, ReworkRequest $request, array $fields): void
    {
        $payload = json_encode(['project' => $request->project, 'number' => (string) $request->number, ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $subject = null === $fields['change'] ? $request->key() : self::subjectOfAddress($fields['change']);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload, $subject));

        if (!$appended->succeeded()) {
            throw ReworkNotDecided::notRecorded($request, $appended->failure ?? 'no reason given');
        }
    }
}
