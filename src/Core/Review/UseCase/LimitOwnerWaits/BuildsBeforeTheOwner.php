<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Build\Contract\ChangesOfIssue;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\OwnerCapOnBuilds;
use Intakt\Core\Review\Domain\QueuedRequest;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Override;

// Which tasks are known to need the owner before they are built, from Intakt's own records of their earlier work alone, because a title, a label or a task's text is no proof of what its change touches: docs/architecture/handed-to-intakt.md
final readonly class BuildsBeforeTheOwner implements OwnerCapOnBuilds
{
    private const array KINDS = [LedgerEventKind::OwnerDecisionsShown, LedgerEventKind::OwnerAsked, LedgerEventKind::OwnerWaitQueued, LedgerEventKind::OwnerWaitEnded, LedgerEventKind::PushApprovalAsked, LedgerEventKind::PushApprovalEnded];

    public function __construct(
        private Ledger $ledger,
        private ChangesOfIssue $changes,
        private OwnerPlaces $places,
    ) {
    }

    // The task first, because the count of the places can reach the forge and most tasks need no owner.
    #[Override]
    public function commitThatDefers(string $project, int $issue): ?string
    {
        $shown = $this->requestShownBy($project, $issue);

        return $shown instanceof QueuedRequest && $this->places->areFullFor($project, $issue) ? $shown->commit() : null;
    }

    // The newest record of the task decides, because a later head can drop what needed the owner.
    private function requestShownBy(string $project, int $issue): ?QueuedRequest
    {
        $changes = array_map(static fn (ChangeId $change): string => ChangeAddress::canonical($change->value), $this->changes->changesOf($project, $issue));
        $shown = null;

        foreach ($this->ledger->readOfKinds(...self::KINDS) as $line) {
            $about = QueuedRequest::ofLine(PayloadFields::of($line))->about;
            $isOfTheTask = $project === $about->project && ($about instanceof HeldPush ? $issue === $about->issue : in_array(ChangeAddress::canonical($about->change), $changes, true));

            if ($isOfTheTask) {
                $shown = $this->shownAfter($line, new QueuedRequest($about), $shown);
            }
        }

        return $shown;
    }

    private function shownAfter(RecordedEvent $line, QueuedRequest $request, ?QueuedRequest $before): ?QueuedRequest
    {
        return match ($line->event->kind) {
            LedgerEventKind::OwnerAsked, LedgerEventKind::PushApprovalAsked => $request,
            LedgerEventKind::OwnerDecisionsShown => [] === PayloadFields::of($line)->each('decisions') ? null : $request,
            default => $request->about instanceof HeldPush ? $this->afterAPushLine($line, $request, $before) : $before,
        };
    }

    // Nothing once the push was answered or left the queue, because the next build is then the task's own rework of it, which has no pull request to be told by. An end is late when a newer commit or a pull request's record came after the push.
    private function afterAPushLine(RecordedEvent $line, QueuedRequest $request, ?QueuedRequest $before): ?QueuedRequest
    {
        if (LedgerEventKind::OwnerWaitQueued === $line->event->kind) {
            return $request;
        }

        return $before?->about instanceof HeldPush && $request->commit() === $before->commit() ? null : $before;
    }
}
