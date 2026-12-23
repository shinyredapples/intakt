<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\CheckBlockerStalls;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\RunningTaskBuilds;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\HoldingFindings;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\OwedReads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\CommitId;

// Only a finding is named so far, because a missing approval and a red check are the next part of #4885.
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

        $finding = $this->findings->mostSevereAt($blocker->project, $blocker->change, new CommitId($blocker->head));

        return $finding instanceof Finding ? new StalledBlocker($blocker->project, $blocker->change, $blocker->head, $this->named($finding), $finding->id, $blocker->greenAt, $now) : null;
    }

    // A running review is not asked here, because HoldingFindings names no finding while one runs.
    private function isWorkedOn(MarkedBlocker $blocker): bool
    {
        return $this->builds->isRunning($blocker->project, $blocker->issue)
            || $this->isCiRunningOn(new ListedHead($blocker->project, $blocker->change, $blocker->head));
    }

    // Running until the watcher reads another answer, because a failed read, a rate limit or an outage says nothing about the run.
    private function isCiRunningOn(ListedHead $head): bool
    {
        return $this->watched->isCiPendingOn($head) && $this->owed->isOwedOn($head);
    }

    // Redacted before the cut, on one line and without control characters, because a model wrote the words and a notice carries them out of the install.
    private function named(Finding $finding): string
    {
        $line = preg_replace('/[\s\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $this->redactor->redact(mb_scrub($finding->title ?? $finding->text, 'UTF-8'))) ?? '';

        return $finding->severity->value.': '.mb_strimwidth(trim($line), 0, self::FINDING_WIDTH, '…', 'UTF-8');
    }
}
