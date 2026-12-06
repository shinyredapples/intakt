<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\OpenChange;

// From this install's own change_opened rows, because the forge's listing names no branch and the push that opened the pull request recorded the branch it pushed.
final readonly class BranchOfChange
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    /**
     * @throws ReworkInputNotAssembled
     */
    public function branchOf(ReworkRequest $request, OpenChange $change): string
    {
        $branch = null;
        // Encoded as PushRecords encodes the payload, so the narrowed read finds its rows; the decoded fields still decide.
        $mentions = new Mentions('"project":'.json_encode($request->project, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        // The newest matching row, because a later push of the branch is the one that last wrote the pull request; one without a branch refuses, never an older row's branch, because that branch may no longer be the pull request's.
        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $opened = $payload->text('change');

            if ($request->project === $payload->text('project') && null !== $opened && ChangeAddress::sameChange($opened, $change->id->value)) {
                $branch = $payload->text('branch');
            }
        }

        return null === $branch || '' === $branch ? throw ReworkInputNotAssembled::noBranch($request) : $branch;
    }
}
