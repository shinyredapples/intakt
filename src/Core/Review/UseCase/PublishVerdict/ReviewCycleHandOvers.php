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
    // Keyed by ledger event id, because only the operator of an install can confirm the limit a hand-over recorded before the limit was had.
    /**
     * @param array<string, int> $verifiedLimits
     */
    public function __construct(
        private Ledger $ledger,
        private LoggerInterface $logger,
        #[Autowire(param: ReviewServices::VERIFIED_CYCLE_LIMITS)]
        private array $verifiedLimits,
    ) {
    }

    // Null for a newest hand-over that is a missed CI start, for none, and for an unknown limit, because publishing a guessed or stale limit would tell the caller a wrong final answer.
    public function limitToPublish(PublishReviewCyclesHandOver $command): ?int
    {
        $claim = $this->newestClaimOf($command);
        if (!$claim instanceof RecordedEvent || LedgerEventKind::ReviewCyclesHandedOver !== $claim->event->kind) {
            $this->logger->info('The newest hand-over of the head is not one at the review cycle limit, so the queued answer is not published.', ['project' => $command->project, 'change' => $command->change, 'head' => $command->head, 'newest' => $claim?->event->kind->value]);

            return null;
        }

        return $this->limitOf($claim, $command);
    }

    private function newestClaimOf(PublishReviewCyclesHandOver $command): ?RecordedEvent
    {
        $claims = $this->ledger->readOfKindsMentioning(new Mentions($command->head), LedgerEventKind::ReviewCyclesHandedOver, LedgerEventKind::CiStartHandedOver);

        return array_last(array_values(array_filter([...$claims], static fn (RecordedEvent $claim): bool => self::names($claim, $command))));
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
        $limit = $fields->has('limit') ? $fields->number('limit') : ($this->verifiedLimits[$claim->id->toRfc4122()] ?? null);
        if (null !== $limit && $limit >= 1) {
            return $limit;
        }

        $this->logger->warning('The hand-over of {head} at the review cycle limit names no limit it was handed over at, so it is not published; confirm the limit in force at {handed_over_at} and add it for {event} under intakt.review.verified_cycle_limits.', [
            'project' => $command->project,
            'change' => $command->change,
            'head' => $command->head,
            'event' => $claim->id->toRfc4122(),
            'handed_over_at' => $claim->recordedAt->format(DATE_ATOM),
        ]);

        return null;
    }
}
