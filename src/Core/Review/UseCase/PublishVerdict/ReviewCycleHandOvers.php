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
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The ledger, not the queued command, says what a delivery publishes, because a command queued for an older hand-over of the head must not publish once a newer one stands, and the setting may have changed since (issue #5292). The caller reads it under the change's publication lock.
final readonly class ReviewCycleHandOvers
{
    // Keyed by ledger event id, because only the operator of an install can confirm the limit a hand-over recorded before the limit was had. Typed as mixed values, because a quoted number in the configuration reaches here as a string.
    /**
     * @param array<string, mixed> $verifiedLimits
     */
    public function __construct(
        private Ledger $ledger,
        private LoggerInterface $logger,
        #[Autowire(param: ReviewServices::VERIFIED_CYCLE_LIMITS)]
        private array $verifiedLimits,
    ) {
    }

    // Null for a newest hand-over that is a missed CI start, for none, and for an unknown limit, because publishing a guessed or stale limit would tell the caller a wrong final answer.
    public function toPublish(PublishReviewCyclesHandOver $command): ?HandOverToPublish
    {
        $claims = $this->claimsOf($command);
        $claim = array_last($claims);
        if (!$claim instanceof RecordedEvent || LedgerEventKind::ReviewCyclesHandedOver !== $claim->event->kind) {
            $this->logger->info('The newest hand-over of the head is not one at the review cycle limit, so the queued answer is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'newest' => $claim?->event->kind->value]);

            return null;
        }

        $limit = $this->limitOf($claim, $command);

        return null === $limit ? null : new HandOverToPublish($limit, $this->firstLimitOf($claims));
    }

    /**
     * @return list<RecordedEvent>
     */
    private function claimsOf(PublishReviewCyclesHandOver $command): array
    {
        $claims = $this->ledger->readOfKindsMentioning(new Mentions($command->head), LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver);

        return array_values(array_filter([...$claims], static fn (RecordedEvent $claim): bool => self::names($claim, $command)));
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
        $limit = $this->knownLimitOf($claim);
        if (null !== $limit) {
            return $limit;
        }

        if (PayloadFields::of($claim)->has('limit')) {
            $this->logger->warning('The hand-over {event} of {head} recorded a review cycle limit that is not a whole number of at least 1, so it is not published and no confirmed limit replaces a recorded one.', $this->contextOf($claim, $command));

            return null;
        }

        $this->logger->warning(null === ($this->verifiedLimits[$claim->id->toRfc4122()] ?? null)
            ? 'The hand-over of {head} at the review cycle limit names no limit it was handed over at, so this delivery publishes nothing and is not tried again. A limit you confirm for {event} under intakt.review.verified_cycle_limits (the one in force at {handed_over_at}) is used only by a later delivery for this head; none is sent by itself.'
            : 'The limit confirmed for the hand-over {event} of {head} under intakt.review.verified_cycle_limits is not a whole number of at least 1, so this delivery publishes nothing and is not tried again. A corrected limit (the one in force at {handed_over_at}, a number without quotes) is used only by a later delivery for this head; none is sent by itself.', $this->contextOf($claim, $command));

        return null;
    }

    // A recorded field keeps intakt.review.verified_cycle_limits from being read, so a bad recorded limit gets its own warning above and never one pointing the operator there.
    private function knownLimitOf(RecordedEvent $claim): ?int
    {
        $fields = PayloadFields::of($claim);
        $limit = $fields->has('limit') ? $fields->number('limit') : ($this->verifiedLimits[$claim->id->toRfc4122()] ?? null);

        return is_int($limit) && $limit >= 1 ? $limit : null;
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

    // Read without a warning, because the delivery publishes the newest claim, and an older claim whose limit is unknown only keeps the head-only marker.
    /**
     * @param list<RecordedEvent> $claims
     */
    private function firstLimitOf(array $claims): ?int
    {
        $first = array_first(array_values(array_filter($claims, static fn (RecordedEvent $claim): bool => LedgerEventKind::ReviewCyclesHandedOver === $claim->event->kind)));

        return $first instanceof RecordedEvent ? $this->knownLimitOf($first) : null;
    }
}
