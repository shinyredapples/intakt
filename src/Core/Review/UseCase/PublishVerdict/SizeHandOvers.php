<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// The ledger, not the queued command, says what a delivery publishes, because the head may have been put back, measured again or handed over for another cause since the command was queued.
final readonly class SizeHandOvers
{
    public function __construct(
        private Ledger $ledger,
        private ReviewRounds $rounds,
        private LoggerInterface $logger,
    ) {
    }

    // For the delivery, under the publication lock, so its log says why a queued answer was dropped.
    public function claimToPublish(PublishSizeHandOver $command): ?SizeHandOverClaim
    {
        return $this->publishableClaimOf($command, $this->logger);
    }

    // For the pass over the open changes, quiet also about an unusable row, because it asks for every open change on every pass and nobody can correct a recorded row.
    public function claimToCatchUp(PublishSizeHandOver $command): ?SizeHandOverClaim
    {
        return $this->publishableClaimOf($command, new NullLogger());
    }

    // One decision for both, so the pass never queues what the delivery would drop. Null once a later decision or verdict stands for the head, because publishing over it would tell the caller a wrong final answer.
    private function publishableClaimOf(PublishSizeHandOver $command, LoggerInterface $explained): ?SizeHandOverClaim
    {
        $newest = $this->newestDecisionOn($command);
        if (!$newest instanceof RecordedEvent || LedgerEventKind::HeadSplitRequested !== $newest->event->kind) {
            $explained->info('The newest decision on {head} is not a hand-over for its size, so the queued answer is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'newest' => $newest?->event->kind->value]);

            return null;
        }

        if ($this->rounds->publishedSince($command, $newest->recordedAt)) {
            $explained->info('A verdict of {head} was published after its hand-over for its size, so the hand-over is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head]);

            return null;
        }

        $claim = $this->claimOf($newest, $command);
        if (!$claim instanceof SizeHandOverClaim) {
            $explained->warning('The hand-over {event} of {head} for its size recorded no readable size past a readable limit, so it is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'event' => $newest->id->toRfc4122()]);
        }

        return $claim;
    }

    // A size within the limit counts as a decision too, because the lane records one only for a head it takes up again; a hand-back for a failed boot as well, because its answer and this one would otherwise overwrite each other's status on every pass.
    private function newestDecisionOn(PublishSizeHandOver $command): ?RecordedEvent
    {
        $decisions = $this->ledger->readOfKindsMentioning(new Mentions($command->head), LedgerEventKind::HeadSplitRequested, LedgerEventKind::HeadSized, LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver, LedgerEventKind::HeadRed);

        return array_last(array_values(array_filter([...$decisions], static fn (RecordedEvent $decision): bool => self::names($decision, $command) && (LedgerEventKind::HeadRed !== $decision->event->kind || HandedBackBoot::isRecordedBy($decision)))));
    }

    private static function names(RecordedEvent $decision, PublishSizeHandOver $command): bool
    {
        $fields = PayloadFields::of($decision);
        $change = $fields->text('change');

        return $command->project === $fields->text('project') && $command->head === $fields->text('head') && null !== $change && ChangeAddress::sameChange($change, $command->change);
    }

    // Only a size written as null means a change too large to read, because a missing or malformed one would otherwise be published as that; a size within the limit contradicts the hand-over, so publishing it would tell the caller something false.
    private function claimOf(RecordedEvent $split, PublishSizeHandOver $command): ?SizeHandOverClaim
    {
        $fields = PayloadFields::of($split);
        [$characters, $limit] = [$fields->number('characters'), $fields->number('limit')];
        $isTooLargeToRead = $fields->has('characters') && $fields->lacks('characters');

        if (null === $limit || $limit < 1 || (!$isTooLargeToRead && ($characters ?? 0) <= $limit)) {
            return null;
        }

        return new SizeHandOverClaim($characters, $limit, $fields->text('change') ?? $command->change);
    }
}
