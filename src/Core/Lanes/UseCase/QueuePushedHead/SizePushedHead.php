<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Lanes\Domain\MeasuredHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\PushedHeadSize;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeTooLargeToRead;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Without a model call, because a size is plain code (docs/design/05-architecture/07-reviews.md): a head past the split tier is neither reviewed nor sent back, since the Developer cannot split a pushed pull request, so it goes to the Maintainer (#468).
final readonly class SizePushedHead implements PushedHeadSizing
{
    /**
     * @param array<string, array{repository: string, base: string, task: string, github?: string}> $projects
     */
    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        private ReviewSizeLimits $limits,
        private ReviewLaneHeads $heads,
        private Ledger $ledger,
        private IssueOfChange $issues,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // The recorded measurement spares a second diff and nothing more: the merge base, the limit and the lane's entry are read on every screening, because each may have changed since.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening
    {
        $pushed = new PushedHead($project, $change, $head);
        $source = $this->sourceOf($pushed);
        // Before the recorded size, because a project taken out of the watched ones since the measurement starts nothing and hands nothing over.
        if (!$source instanceof ChangeSource) {
            return PushedHeadScreening::Unread;
        }

        $standing = $this->standingOf($pushed, $this->entryOf($pushed));
        if (PushedHeadScreening::Within !== $standing) {
            return $standing;
        }

        $measured = $this->recordedAtTheSameBase($pushed, $source) ?? $this->measured($pushed, $source);
        if (!$measured instanceof MeasuredHead) {
            return PushedHeadScreening::Unread;
        }

        $limit = $this->limits->for($project)->characters;

        return $measured->size->isPast($limit) ? $this->requestedSplit($pushed, $measured, $limit) : $this->allowed($pushed, $measured, $limit);
    }

    private function sourceOf(PushedHead $pushed): ?ChangeSource
    {
        $project = $this->projects[$pushed->project] ?? null;
        if (null === $project) {
            $this->logger->warning('A pushed head of a project that is not watched is not measured, so it stays unstarted.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash]);

            return null;
        }

        return new ChangeSource($project['repository'], $project['base']);
    }

    private function entryOf(PushedHead $pushed): ?ReviewLaneHead
    {
        return $this->heads->queued($pushed->project, $pushed->change);
    }

    // Whatever the head measures, because an entry of another commit means a push replaced the head, and one that waits for its split is with the Maintainer, also after the limit rose.
    private function standingOf(PushedHead $pushed, ?ReviewLaneHead $entry): PushedHeadScreening
    {
        return match (true) {
            !$entry instanceof ReviewLaneHead => PushedHeadScreening::Within,
            $entry->head !== $pushed->head->hash => PushedHeadScreening::Unread,
            $entry->handedOverAt instanceof DateTimeImmutable && LedgerEventKind::HeadSplitRequested === $this->newestRowOf($pushed)?->event->kind => PushedHeadScreening::PastSplitTier,
            default => PushedHeadScreening::Within,
        };
    }

    private function newestRowOf(PushedHead $pushed): ?RecordedEvent
    {
        $rows = $this->ledger->readOfKindsMentioning(new Mentions($pushed->head->hash), LedgerEventKind::HeadSized, LedgerEventKind::HeadSplitRequested);

        return array_last(array_values(array_filter([...$rows], fn (RecordedEvent $row): bool => $this->names($row, $pushed))));
    }

    private function names(RecordedEvent $row, PushedHead $pushed): bool
    {
        $fields = PayloadFields::of($row);

        return $pushed->project === $fields->text('project') && $pushed->change->value === $fields->text('change') && $pushed->head->hash === $fields->text('head');
    }

    // Only while the head still branches off the same commit, because a base that moved to another one gives the same head another diff; a row without its merge base is measured again.
    private function recordedAtTheSameBase(PushedHead $pushed, ChangeSource $source): ?MeasuredHead
    {
        $newest = $this->newestRowOf($pushed);
        if (!$newest instanceof RecordedEvent) {
            return null;
        }

        $fields = PayloadFields::of($newest);
        [$characters, $base] = [$fields->number('characters'), $fields->text('base')];
        if (null === $characters || null === $base) {
            return null;
        }

        $current = $this->answerTo(new MergeBaseAt($source, $pushed->change, $pushed->head));

        return $current instanceof CommitId && $current->hash === $base ? new MeasuredHead(new PushedHeadSize($characters), $current) : null;
    }

    // Without the bus's wrapper, because the watcher tells a head not fetched yet, a disk hold and a rate limit from a failure by the exception itself.
    /**
     * @throws Throwable
     */
    private function answerTo(QueryMessage $query): mixed
    {
        try {
            return $this->queries->dispatch($query)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            throw array_first($failed->getWrappedExceptions()) ?? $failed;
        }
    }

    // Read before any write, so no transaction waits on git. A read of another commit proves nothing about this one, because a push may have replaced it meanwhile. A change too large to read is oversize and no failure, because it stays too large on every tick.
    private function measured(PushedHead $pushed, ChangeSource $source): ?MeasuredHead
    {
        try {
            $whole = $this->answerTo(new WholeChangeAt($source, $pushed->change, $pushed->head));
        } catch (ForgeReadFailed $failed) {
            $tooLarge = ChangeTooLargeToRead::causeOf($failed);

            return $tooLarge instanceof ChangeTooLargeToRead ? new MeasuredHead(PushedHeadSize::tooLargeToRead(), $tooLarge->base) : throw $failed;
        }

        return $whole instanceof WholeChange && $whole->change->commits->head->equals($pushed->head) ? new MeasuredHead(PushedHeadSize::ofPatch($whole->change->diff->patch, $whole->mainsDocsPatch), $whole->change->commits->base) : null;
    }

    // The hand-over of exactly this commit, its record and its queued publication in one transaction, so a head never leaves the lane without the size a reader looks for or the answer its caller waits for, and a head a push replaced is never touched.
    private function requestedSplit(PushedHead $pushed, MeasuredHead $measured, int $limit): PushedHeadScreening
    {
        $split = $this->eventOf($pushed, $measured, $limit);

        try {
            $waits = $this->heads->atomically(fn (): bool => $this->handedOverNow($pushed) ? $this->hasRequestedSplit(new LedgerEvent(LedgerEventKind::HeadSplitRequested, $split, $pushed->project), $pushed) : $this->heads->isHandedOver($pushed));
        } catch (UniqueConstraintViolationException) {
            // Another turn queued a head of the change first, so nothing is decided from this one's older view and the next tick screens again.
            return PushedHeadScreening::Unread;
        }

        return $waits ? PushedHeadScreening::PastSplitTier : PushedHeadScreening::Unread;
    }

    // Put together before the transaction, because the task's look-up needs no lock and a push that lands during it must be seen by the check under the lock.
    private function eventOf(PushedHead $pushed, MeasuredHead $measured, int $limit): string
    {
        return json_encode(['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'base' => $measured->mergeBase->hash, 'characters' => $measured->size->characters, 'limit' => $limit, 'task' => $this->issues->issueOf($pushed->project, $pushed->change)], JSON_THROW_ON_ERROR);
    }

    // The conditional write comes first and decides, so of two screenings at once only the one that handed the entry over records it. A change without an entry (its head went back or is in review) gets one, because a head no entry shows would wait with nobody told.
    private function handedOverNow(PushedHead $pushed): bool
    {
        if ($this->heads->handOverCommit($pushed, $this->clock->now())) {
            return true;
        }

        if ($this->entryOf($pushed) instanceof ReviewLaneHead) {
            return false;
        }

        $this->heads->queueUnlessQueued($pushed, $this->clock->now());

        return $this->heads->handOverCommit($pushed, $this->clock->now());
    }

    // Thrown, because without the row the hand-over rolls back, and a head that waits for its split with nobody told must count as failed.
    /**
     * @throws SplitRequestNotRecorded
     */
    private function hasRequestedSplit(LedgerEvent $event, PushedHead $pushed): true
    {
        $recorded = $this->ledger->append($event);
        if (!$recorded->succeeded()) {
            throw SplitRequestNotRecorded::because((string) $recorded->failure);
        }

        $this->commands->dispatch(new PublishSizeHandOver($pushed->project, $pushed->change->value, $pushed->head->hash));

        return true;
    }

    // Decided again under the entry's lock, so no push replaces the head between the check and the record, and once more after the commit, because a change without an entry has no row to lock and a push may have added one meanwhile.
    private function allowed(PushedHead $pushed, MeasuredHead $measured, int $limit): PushedHeadScreening
    {
        if (!$this->isRecordedWithin($pushed, $measured)) {
            $sized = $this->eventOf($pushed, $measured, $limit);
            $this->heads->atomically(fn (): bool => PushedHeadScreening::Within === $this->standingOf($pushed, $this->heads->heldForWriting($pushed->project, $pushed->change)) && $this->isRecorded(new LedgerEvent(LedgerEventKind::HeadSized, $sized, $pushed->project), $pushed));
        }

        return $this->standingOf($pushed, $this->entryOf($pushed));
    }

    private function isRecordedWithin(PushedHead $pushed, MeasuredHead $measured): bool
    {
        $newest = $this->newestRowOf($pushed);

        return LedgerEventKind::HeadSized === $newest?->event->kind && PayloadFields::of($newest)->text('base') === $measured->mergeBase->hash;
    }

    private function isRecorded(LedgerEvent $event, PushedHead $pushed): bool
    {
        $recorded = $this->ledger->append($event);
        if (!$recorded->succeeded()) {
            $this->logger->warning('The size of a pushed head was not recorded, so the next tick screens it again.', ['kind' => $event->kind->value, 'project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }
}
