<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\Opening;

// From this install's own change_opened rows, because the forge's author is the bot account, which another install of the same App shares; only an opening that created the pull request counts, because a push also updates an open pull request of the branch, which another install of the App or someone else may have opened.
final readonly class OpenedByThisInstall
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    public function isOpenedHere(string $project, OpenChange $change): bool
    {
        // Encoded as PushRecords encodes the payload, so the narrowed read finds its rows; the decoded fields still decide.
        $mentions = new Mentions('"project":'.json_encode($project, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        foreach ($this->ledger->readOfKindsMentioning($mentions, LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $opened = $payload->text('change');

            if ($project === $payload->text('project') && Opening::Created->value === $payload->text('opening') && null !== $opened && ChangeAddress::sameChange($opened, $change->id->value)) {
                return true;
            }
        }

        return false;
    }
}
