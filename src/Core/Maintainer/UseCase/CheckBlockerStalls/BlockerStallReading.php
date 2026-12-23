<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\CheckBlockerStalls;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\RunningTaskBuilds;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StallHold;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\HoldingFindings;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\OwedReads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\CommitId;

final readonly class BlockerStallReading
{
    // Counted from the green moment, because an advisory fix is to merge within the hour: docs/design/05-architecture/08-merge.md#blockers
    public const string LIMIT = '30 minutes';

    // Short enough for a card's heading and a phone notice, because a finding without a title is named by its whole text.
    private const int FINDING_WIDTH = 120;

    public function __construct(
        private ListedHeads $listed,
        private HoldingFindings $findings,
        private RunningTaskBuilds $builds,
        private WatchedHeads $watched,
        private OwedReads $owed,
        private Redactor $redactor,
    ) {
    }

    // Null for a blocker that is merged, closed, replaced by a new head, green for less than the limit or worked on, because the owner has nothing to do there.
    public function of(MarkedHeads $marked, DateTimeImmutable $now): ?StalledBlocker
    {
        $blocker = $marked->markOf($this->listed->headOf($marked->project, $marked->change));

        if (!$blocker instanceof MarkedBlocker || $blocker->greenAt > $now->modify('-'.self::LIMIT) || $this->isWorkedOn($blocker)) {
            return null;
        }

        $hold = $this->holdOn($blocker);

        return $hold instanceof StallHold ? new StalledBlocker($blocker->project, $blocker->change, $blocker->head, $hold, $blocker->greenAt, $now) : null;
    }

    private function isWorkedOn(MarkedBlocker $blocker): bool
    {
        return $this->builds->isRunning($blocker->project, $blocker->issue)
            || $this->findings->isUnderReview($blocker->project, $blocker->change)
            || $this->isCiRunningOn($this->headOf($blocker));
    }

    // Running until the watcher reads another answer, because a failed read, a rate limit or an outage says nothing about the run.
    private function isCiRunningOn(ListedHead $head): bool
    {
        return $this->watched->isCiPendingOn($head) && $this->owed->isOwedOn($head);
    }

    private function headOf(MarkedBlocker $blocker): ListedHead
    {
        return new ListedHead($blocker->project, $blocker->change, $blocker->head);
    }

    // The red check first, because no review settles a head whose CI failed, and its approval is withdrawn; the approval last, because an open finding is why it is missing. Null for a head nothing here holds: approved, green and not merged yet.
    private function holdOn(MarkedBlocker $blocker): ?StallHold
    {
        if ($this->isCiRedOn($this->headOf($blocker))) {
            return StallHold::redCheck();
        }

        $head = new CommitId($blocker->head);
        $finding = $this->findings->mostSevereAt($blocker->project, $blocker->change, $head);

        if ($finding instanceof Finding) {
            return StallHold::ofFinding($this->named($finding), $finding->id);
        }

        return $this->findings->lacksApprovalAt($blocker->project, $blocker->change, $head) ? StallHold::missingApproval() : null;
    }

    // Only while the watcher has not read it green since, because a rerun that turned green writes no line.
    private function isCiRedOn(ListedHead $head): bool
    {
        return $this->watched->isCiRedOn($head) && $this->owed->isOwedOn($head);
    }

    // Redacted before the cut, on one line and without control characters, because a model wrote the words and a notice carries them out of the install.
    private function named(Finding $finding): string
    {
        $line = preg_replace('/[\s\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $this->redactor->redact(mb_scrub($finding->title ?? $finding->text, 'UTF-8'))) ?? '';

        return $finding->severity->value.': '.mb_strimwidth(trim($line), 0, self::FINDING_WIDTH, '…', 'UTF-8');
    }
}
