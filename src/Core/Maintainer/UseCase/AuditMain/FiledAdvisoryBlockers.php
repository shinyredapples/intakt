<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Domain\AdvisoryFinding;

// One subject per project and set of advisories, so the issue of a set is the newest row alone.
final readonly class FiledAdvisoryBlockers
{
    public function __construct(private Ledger $ledger)
    {
    }

    // Answered per finding and not per set, because an issue closed while main still fails must be filed again once CI fails anew, on main or on the open heads.
    public function cover(AdvisoryFinding $finding): bool
    {
        $newest = $this->newestOf($finding);

        return [$finding->main->hash, $finding->failedAt] === [$newest?->text('main'), $newest?->text('failed_at')];
    }

    public function issueOf(AdvisoryFinding $finding): ?int
    {
        return $this->newestOf($finding)?->number('issue');
    }

    /**
     * @throws MainAuditNotRecorded
     */
    public function record(AdvisoryFinding $finding, int $issue): void
    {
        $payload = json_encode([
            'project' => $finding->project,
            'main' => $finding->main->hash,
            'failed_at' => $finding->failedAt,
            'advisories' => $finding->ids(),
            'issue' => $issue,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::AdvisoryBlockerFiled, $payload, $this->subjectOf($finding)));

        if (!$appended->succeeded()) {
            throw MainAuditNotRecorded::forTheBlocker($issue, $appended->failure ?? 'no reason given');
        }
    }

    private function newestOf(AdvisoryFinding $finding): ?PayloadFields
    {
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::AdvisoryBlockerFiled, $this->subjectOf($finding));

        return $newest instanceof RecordedEvent ? PayloadFields::of($newest) : null;
    }

    // The fingerprint first, because its fixed length keeps it apart from any project name.
    private function subjectOf(AdvisoryFinding $finding): string
    {
        return 'advisory-blocker:'.$finding->fingerprint().':'.$finding->project;
    }
}
