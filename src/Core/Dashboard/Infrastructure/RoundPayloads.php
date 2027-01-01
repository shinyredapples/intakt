<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Closure;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundSource;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadDefaults;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\CatchUpOwed;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\ReviewerBlocked;
use Intakt\Core\Review\Contract\ReviewerFailed;
use Intakt\Core\Review\Contract\ReviewerFindingsRecorded;
use Intakt\Core\Review\Contract\ReviewerStarted;
use Intakt\Core\Review\Contract\ReviewerStopped;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\RoundUsage;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

// The writers' payload classes describe today's rows, so a row written before a key existed is read with the value the pages always showed for it; any other row that does not deserialize reads as null and is skipped.
final readonly class RoundPayloads
{
    private const array UNNAMED_START = ['change' => '', 'task' => ''];

    private const array UNMARKED_VERDICT = ['mode' => ProjectMode::Live];
    private const array UNRECORDED_FINDINGS = ['findings' => [], 'dropped' => []];

    // The kinds reviewerRowOf() reads, kept beside it, because the board reads exactly these rows for the cards it shows.
    public const array REVIEWER_ROWS = [
        LedgerEventKind::ReviewerStarted,
        LedgerEventKind::VerdictReceived,
        LedgerEventKind::ReviewerFailed,
        LedgerEventKind::ReviewerBlocked,
        LedgerEventKind::ReviewerStopped,
        LedgerEventKind::CatchUpOwed,
    ];

    // Keys cover every input because workers share immutable decodings across requests. Large rows bypass the cache to bound memory.
    private const int MAX_BYTES = 8192;
    private ArrayAdapter $decoded;
    private ArrayAdapter $reviewers;
    private ArrayAdapter $calls;
    private ArrayAdapter $findings;

    public function __construct(
        private LedgerPayloads $payloads,
        private RequestStack $requests = new RequestStack(),
    ) {
        $this->decoded = new ArrayAdapter(
            defaultLifetime: 300,
            deepClone: false,
            maxItems: 4096,
        );
        // Separate bounds because a pass over usage history would otherwise evict the rows every page needs.
        $this->reviewers = new ArrayAdapter(
            defaultLifetime: 300,
            deepClone: false,
            maxItems: 12288,
        );
        $this->findings = new ArrayAdapter(
            defaultLifetime: 300,
            deepClone: false,
            maxItems: 2048,
        );
        $this->calls = new ArrayAdapter(
            defaultLifetime: 300,
            deepClone: false,
            maxItems: 12288,
        );
    }

    public function startOf(RecordedEvent $recorded): ?ReviewedRound
    {
        $payload = $recorded->event->payload;
        if (!$this->canCache($payload, self::MAX_BYTES)) {
            return $this->decodeStart($recorded);
        }

        $key = 'start.'.hash('sha256', $recorded->recordedAt->format('U.u e').'|'.$payload);

        return $this->decoded->get($key, fn (): ?ReviewedRound => $this->decodeStart($recorded));
    }

    // Only the judge's marks, with no findings, because the call stands where the finding text was not recorded (rounds judged before it was) or an entry is unreadable; checkedFindingsOf() reads the findings.
    public function verdictStepOf(RecordedEvent $recorded): ?VerdictStepDone
    {
        $payload = $recorded->event->payload;
        if (!$this->canCache($payload, self::MAX_BYTES)) {
            return $this->decodeVerdict($recorded);
        }

        return $this->decoded->get('verdict.'.hash('sha256', $payload), fn (): ?VerdictStepDone => $this->decodeVerdict($recorded));
    }

    /**
     * @return list<VerdictStepDoneFinding>|null
     */
    // Null when the row recorded no findings, so the page can tell a round judged before the text was recorded.
    public function checkedFindingsOf(RecordedEvent $recorded): ?array
    {
        $payload = $recorded->event->payload;
        $decode = fn (): ?array => $this->payloads->entriesOf($recorded, 'findings', VerdictStepDoneFinding::class);

        return $this->canCache($payload, self::MAX_BYTES) ? $this->findings->get(hash('sha256', $payload), $decode) : $decode();
    }

    // False when an entry of the row's findings does not deserialize, or when an id the judge marked (on the act list, as a follow-up or in an entry's merges) is not among the findings read, because a count must not read part of the round as the whole; a row without findings is the marks-only kind the callers tell apart.
    /**
     * @param list<VerdictStepDoneFinding> $read
     */
    public function isEveryCheckedFindingRecorded(RecordedEvent $recorded, VerdictStepDone $verdict, array $read): bool
    {
        $row = json_decode($recorded->event->payload, true);
        $entries = is_array($row) ? ($row['findings'] ?? null) : null;

        if (!is_array($entries)) {
            return true;
        }

        $ids = array_map(static fn (VerdictStepDoneFinding $finding): string => $finding->id, $read);
        $marked = array_merge([...$verdict->act], [...$verdict->followUps], ...array_map(static fn (VerdictStepDoneFinding $finding): array => [...$finding->merged], $read));

        return count($entries) === count($read) && [] === array_diff($marked, $ids);
    }

    // Empty for a row written before drop reasons were recorded, because it dropped nothing the page could show; an unreadable entry is left out, because one bad entry must not hide the others.
    /**
     * @return list<DroppedFinding>
     */
    public function droppedOf(RecordedEvent $recorded): array
    {
        return $this->payloads->entriesOf($recorded, 'dropped', DroppedFinding::class) ?? [];
    }

    public function reviewerRowOf(RecordedEvent $recorded): ReviewerStarted|VerdictReceived|ReviewerFailed|ReviewerBlocked|ReviewerStopped|CatchUpOwed|null
    {
        if (!in_array($recorded->event->kind, self::REVIEWER_ROWS, true)) {
            return null;
        }

        return $this->smallRow($this->reviewers, $recorded, $this->decodeReviewer(...));
    }

    public function reviewerFindingsOf(RecordedEvent $recorded): ?ReviewerFindingsRecorded
    {
        return LedgerEventKind::ReviewerFindingsRecorded === $recorded->event->kind
            ? $this->smallRow($this->reviewers, $recorded, $this->decodeReporter(...))
            : $this->decodeReporter($recorded);
    }

    public function usageOf(RecordedEvent $recorded): UsageStarted|UsageSettled|UsageUnsettled|null
    {
        return $this->smallRow($this->calls, $recorded, fn (RecordedEvent $row): UsageStarted|UsageSettled|UsageUnsettled|null => RoundUsage::of($row, $this->payloads));
    }

    public function readUsageStart(RecordedEvent $recorded): RecordedEvent|UsageStarted|null
    {
        return RoundUsage::readStart($recorded, $this->payloads);
    }

    /**
     * @param list<RecordedEvent|UsageStarted> $rows
     */
    public function usageIn(array $rows): RoundUsage
    {
        return RoundUsage::decodedBy($rows, $this->usageOf(...));
    }

    // Background workers page through large ledgers, so they must release each page of decoded calls before reading the next.
    private function canCache(string $payload, int $limit): bool
    {
        return strlen($payload) <= $limit && $this->requests->getCurrentRequest() instanceof Request;
    }

    private function decodeStart(RecordedEvent $recorded): ?ReviewedRound
    {
        $numbered = $this->payloads->of($recorded, ReviewStarted::class, new PayloadDefaults(...self::UNNAMED_START));

        if ($numbered instanceof ReviewStarted) {
            return $this->reviewedRound($numbered, $numbered->number, $recorded);
        }

        $unnumbered = $this->payloads->of($recorded, UnnumberedStart::class);

        return $unnumbered instanceof UnnumberedStart && null === $unnumbered->number ? $this->reviewedRound($unnumbered->asStarted(), null, $recorded) : null;
    }

    private function decodeVerdict(RecordedEvent $recorded): ?VerdictStepDone
    {
        return $this->payloads->ofWithout($recorded, VerdictStepDone::class, new PayloadDefaults(...self::UNRECORDED_FINDINGS));
    }

    private function decodeReviewer(RecordedEvent $recorded): ReviewerStarted|VerdictReceived|ReviewerFailed|ReviewerBlocked|ReviewerStopped|CatchUpOwed|null
    {
        return match ($recorded->event->kind) {
            LedgerEventKind::ReviewerStarted => $this->payloads->of($recorded, ReviewerStarted::class),
            LedgerEventKind::VerdictReceived => $this->verdictOf($recorded),
            LedgerEventKind::ReviewerFailed => $this->payloads->of($recorded, ReviewerFailed::class),
            LedgerEventKind::ReviewerBlocked => $this->payloads->of($recorded, ReviewerBlocked::class),
            LedgerEventKind::ReviewerStopped => $this->payloads->of($recorded, ReviewerStopped::class),
            LedgerEventKind::CatchUpOwed => $this->payloads->of($recorded, CatchUpOwed::class),
            default => null,
        };
    }

    // Only small immutable records because the cache survives long enough to serve another page in this worker.
    /**
     * @template T of object
     *
     * @param Closure(RecordedEvent): ?T $decode
     *
     * @return ?T
     */
    private function smallRow(ArrayAdapter $cache, RecordedEvent $row, Closure $decode): ?object
    {
        $event = $row->event;
        if (!$this->canCache($event->payload, 1024)) {
            return $decode($row);
        }

        return $cache->get($event->kind->value.'.'.hash('sha256', $event->payload), static fn (): ?object => $decode($row));
    }

    private function decodeReporter(RecordedEvent $recorded): ?ReviewerFindingsRecorded
    {
        // A severity outside the enum leaves the severities unavailable, because the reporter's finding ids must still count when its severities cannot be read.
        return $this->payloads->of($recorded, ReviewerFindingsRecorded::class)
            ?? $this->payloads->ofWithout($recorded, ReviewerFindingsRecorded::class, new PayloadDefaults(severities: null));
    }

    // Live when the mode is absent or unreadable, because a verdict recorded before the field existed was an ordinary one and its reviewer has answered either way.
    private function verdictOf(RecordedEvent $recorded): ?VerdictReceived
    {
        $unmarked = new PayloadDefaults(...self::UNMARKED_VERDICT);

        return $this->payloads->of($recorded, VerdictReceived::class, $unmarked)
            ?? $this->payloads->ofWithout($recorded, VerdictReceived::class, $unmarked);
    }

    private function reviewedRound(ReviewStarted $started, ?int $number, RecordedEvent $recorded): ReviewedRound
    {
        return new ReviewedRound(
            new RoundStart($started->round, $started->project, $started->reviewers),
            new RoundPlace($started->change, $number, $this->sourceOf($started)),
            $recorded->recordedAt,
            $started->quorum,
            speedFactor: $this->payloads->of($recorded, ReplayedStart::class)?->factor(),
            publishedTextLeftOut: $started->publishedTextLeftOut,
        );
    }

    // Null unless all three are non-empty, because a start recorded before they existed must not be guessed at.
    private function sourceOf(ReviewStarted $started): ?RoundSource
    {
        $repository = $started->repository ?? '';
        $base = $started->base ?? '';

        if ('' === $repository || '' === $base || '' === $started->task) {
            return null;
        }

        return new RoundSource($repository, $base, $started->task);
    }
}
