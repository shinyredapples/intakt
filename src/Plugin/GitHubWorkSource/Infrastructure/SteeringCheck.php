<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemNotAsPlanned;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;

// One write-access rule for the pick and for the recheck of a queued build, so the two cannot drift apart.
final readonly class SteeringCheck
{
    public function __construct(
        private IssueHistories $histories,
        private SteeringAccounts $accounts,
        private IssueReferences $references,
    ) {
    }

    // The listed update time while it still steers, so a queued build reads no later revision.
    public function steeredRevisionOf(string $project, QueuedIssue $issue): DateTimeImmutable|false
    {
        return $this->isStillSteered($project, $issue) ? $issue->updatedAt() : false;
    }

    // Asked again before each pick, because access may have been withdrawn since the item was vouched. The history must still be of the planned item, because an edit in the second of the listing keeps the update time and may add a wait or change a label the plan does not hold. Its labels are vouched again too, because a label removed and applied again in that second by an account without write access leaves the label set as planned.
    public function isStillSteered(string $project, QueuedIssue $issue): bool
    {
        $steers = $this->accessAskedOncePerAccount($project);
        if (!$steers($issue->author())) {
            return false;
        }

        $history = $this->histories->of($project, $issue->number(), $issue->updatedAt());
        if (!$issue->isListedAs($history, $this->references)) {
            throw ItemNotAsPlanned::listedOtherwise($issue->number());
        }

        $vouching = Vouching::of($issue->author(), $history, $steers);
        if (!$vouching->trusted) {
            return false;
        }

        if (!$issue->isVouchedAs($vouching)) {
            throw ItemNotAsPlanned::vouchedOtherwise($issue->number());
        }

        return true;
    }

    // Remembered for one pick only, because the author is often the last editor and the one who applied the labels, and each ask is a forge call.
    /**
     * @return Closure(string): bool
     */
    private function accessAskedOncePerAccount(string $project): Closure
    {
        $answers = [];

        return function (string $account) use ($project, &$answers): bool {
            return $answers[$account] ??= $this->accounts->steers($project, $account);
        };
    }
}
