<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// Intakt's own merge of main holds exactly the work of the head it was made for, so the owner's send-back of that head holds for the merge too, also after the turn that made it ended (docs/design/05-architecture/08-merge.md).
final readonly class OwnerSendBack
{
    public function __construct(
        private Ledger $ledger,
        private WatchedHeads $watched,
    ) {
    }

    // From the commit back to the heads it was made for, because the owner approves the commit the pull request shows by then: that lifts an earlier send-back of the heads under it, while an approval of a head says nothing about a later merge the owner sent back.
    public function standsOn(Land $land, string $commit): bool
    {
        $approval = null;

        foreach ($this->withTheHeadsUnder($land, $commit) as $head) {
            $decision = $this->watched->ownerDecisionOn(new ListedHead($land->project, $land->change, $head));

            if (!$decision instanceof OwnerHeadDecision || true === $approval?->overrides($decision)) {
                continue;
            }

            if (OwnerDecisionKind::Changes === $decision->kind) {
                return true;
            }

            $approval = $decision;
        }

        return false;
    }

    // A merge that did not land can be merged with main again in a later turn, so a commit can have more than one head under it.
    /**
     * @return non-empty-list<string>
     */
    private function withTheHeadsUnder(Land $land, string $commit): array
    {
        $heads = [$commit];

        while (null !== ($under = $this->headUnder($land, array_last($heads))) && !in_array($under, $heads, true)) {
            $heads[] = $under;
        }

        return $heads;
    }

    // From the line that recorded the merge, because the slot forgets it with the turn. A merge a person made has no such line and counts as a head of its own.
    private function headUnder(Land $land, string $merged): ?string
    {
        foreach ($this->ledger->readOfKindsMentioning(new Mentions($merged), LedgerEventKind::LandingMergePrepared) as $recorded) {
            $fields = PayloadFields::of($recorded);

            if ($land->project === $fields->text('project') && $merged === $fields->text('merged') && ChangeAddress::sameChange($fields->text('change') ?? '', $land->change)) {
                return $fields->text('head');
            }
        }

        return null;
    }
}
