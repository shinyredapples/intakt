<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The ledger, not the queued command, says what a delivery publishes, because a command queued for an older hand-over of the head must not publish once a newer one stands, and the setting may have changed since (issue #5292). The delivery reads it under the change's publication lock; the pass that catches up a missing publication reads it without, and the delivery rechecks. One decision for both, so the pass never queues what the delivery would drop.
final readonly class ReviewCycleHandOvers
{
    // Keyed by ledger event id, because only the operator of an install can confirm the limit a hand-over recorded before the limit was had. Typed as mixed values, because a quoted number in the configuration reaches here as a string.
    /**
     * @param array<string, mixed> $verifiedLimits
     */
    public function __construct(
        private Ledger $ledger,
        private ReviewRounds $rounds,
        private LoggerInterface $logger,
        #[Autowire(param: ReviewServices::VERIFIED_CYCLE_LIMITS)]
        private array $verifiedLimits,
    ) {
    }

    // For the delivery, under the publication lock, so its log says why a queued answer was dropped.
    public function claimToPublish(PublishReviewCyclesHandOver $command): ?ReviewCycleClaim
    {
        return $this->publishableClaimOf($command, $this->logger);
    }

    // For the pass over the open changes, quiet about a head it has nothing to publish for, because it asks for every open change on every pass and most heads have no hand-over.
    public function claimToCatchUp(PublishReviewCyclesHandOver $command): ?ReviewCycleClaim
    {
        return $this->publishableClaimOf($command, new NullLogger());
    }

    // Null for a newest hand-over that is a missed CI start, one for the head's size or one for its failed boot, for none, for an unknown limit and for a head with a verdict published since, because publishing a guessed or stale limit, or over a later answer, would tell the caller a wrong final answer. A limit nobody confirmed is logged on each call, so the operator keeps seeing what to confirm while a pass retries it.
    private function publishableClaimOf(PublishReviewCyclesHandOver $command, LoggerInterface $explained): ?ReviewCycleClaim
    {
        $claim = $this->newestClaimOf($command);
        if (!$claim instanceof RecordedEvent || LedgerEventKind::ReviewCyclesHandedOver !== $claim->event->kind) {
            $explained->info('The newest hand-over of the head is not one at the review cycle limit, so the queued answer is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'newest' => $claim?->event->kind->value]);

            return null;
        }

        $limit = $this->limitOf($claim, $command);
        if (null === $limit) {
            return null;
        }

        if ($this->rounds->publishedSince($command, $claim->recordedAt)) {
            $explained->info('A verdict of {head} was published after its hand-over at the review cycle limit, so the hand-over is not published.', ['head' => $command->head, 'project' => $command->project, 'change' => $command->change]);

            return null;
        }

        return new ReviewCycleClaim($limit, PayloadFields::of($claim)->text('change') ?? $command->change);
    }

    // A head handed back for a failed boot counts as handed over again, because both answers would otherwise overwrite each other's status on every pass; any other red line leaves the claim standing.
    private function newestClaimOf(PublishReviewCyclesHandOver $command): ?RecordedEvent
    {
        $claims = $this->ledger->readOfKindsMentioning(new Mentions($command->head), LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver, LedgerEventKind::HeadSplitRequested, LedgerEventKind::HeadRed);

        return array_last(array_values(array_filter([...$claims], static fn (RecordedEvent $claim): bool => self::names($claim, $command) && (LedgerEventKind::HeadRed !== $claim->event->kind || HandedBackBoot::isRecordedBy($claim)))));
    }

    private static function names(RecordedEvent $claim, PublishReviewCyclesHandOver $command): bool
    {
        $fields = PayloadFields::of($claim);
        $change = $fields->text('change');

        return $command->project === $fields->text('project') && $command->head === $fields->text('head') && null !== $change && ChangeAddress::sameChange($change, $command->change);
    }

    // A hand-over recorded before the limit was carries only the completed cycles, which may exceed the limit, so its limit comes from what the operator confirmed and never from the count or the setting.
    private function limitOf(RecordedEvent $claim, PublishReviewCyclesHandOver $command): ?int
    {
        $fields = PayloadFields::of($claim);
        if ($fields->has('limit')) {
            return $this->recordedLimitOf($fields->number('limit'), $claim, $command);
        }

        $verified = $this->verifiedLimits[$claim->id->toRfc4122()] ?? null;
        if (is_int($verified) && $verified >= 1) {
            return $verified;
        }

        $this->logger->warning(null === $verified
            ? 'The hand-over of {head} at the review cycle limit names no limit it was handed over at, so nothing is published for it. A limit you confirm for {event} under intakt.review.verified_cycle_limits (the one in force at {handed_over_at}) is published by the next pass over the open change.'
            : 'The limit confirmed for the hand-over {event} of {head} under intakt.review.verified_cycle_limits is not a whole number of at least 1, so nothing is published for it. A corrected limit (the one in force at {handed_over_at}, a number without quotes) is published by the next pass over the open change.', $this->contextOf($claim, $command));

        return null;
    }

    // A separate warning, because the recorded field keeps intakt.review.verified_cycle_limits from being read, so pointing the operator there would not help.
    private function recordedLimitOf(?int $limit, RecordedEvent $claim, PublishReviewCyclesHandOver $command): ?int
    {
        if (null !== $limit && $limit >= 1) {
            return $limit;
        }

        $this->logger->warning('The hand-over {event} of {head} recorded a review cycle limit that is not a whole number of at least 1, so it is not published and no confirmed limit replaces a recorded one.', $this->contextOf($claim, $command));

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function contextOf(RecordedEvent $claim, PublishReviewCyclesHandOver $command): array
    {
        return [
            'project' => $command->project,
            'change' => $command->change,
            'head' => $command->head,
            'event' => $claim->id->toRfc4122(),
            'handed_over_at' => $claim->recordedAt->format(DATE_ATOM),
        ];
    }
}
