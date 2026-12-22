<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\PushedHeadScreening;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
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
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // The recorded measurement spares a second forge read and nothing more: the limit and the lane's entry are read on every screening, because either may have changed since.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening
    {
        $pushed = new PushedHead($project, $change, $head);
        $source = $this->sourceOf($pushed);
        // Before the recorded size, because a project taken out of the watched ones since the measurement starts nothing and hands nothing over.
        if (!$source instanceof ChangeSource) {
            return PushedHeadScreening::Unread;
        }

        $size = $this->recordedSize($pushed) ?? $this->measuredSize($pushed, $source);
        if (!$size instanceof PushedHeadSize) {
            return PushedHeadScreening::Unread;
        }

        $limit = $this->limits->for($project)->characters;

        return $size->isPast($limit) ? $this->requestedSplit($pushed, $size, $limit) : $this->allowed($pushed, $size, $limit);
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

    private function recordedSize(PushedHead $pushed): ?PushedHeadSize
    {
        $newest = $this->newestRowOf($pushed);
        $characters = $newest instanceof RecordedEvent ? PayloadFields::of($newest)->number('characters') : null;

        return null === $characters ? null : new PushedHeadSize($characters);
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

    // The forge is read before any write, so no transaction waits on it.
    private function measuredSize(PushedHead $pushed, ChangeSource $source): ?PushedHeadSize
    {
        $change = $this->wholeChangeOf($pushed, $source);

        return $change instanceof Change ? PushedHeadSize::ofPatch($change->diff->patch) : null;
    }

    // A read of another commit proves nothing about this one, because a push may have replaced it meanwhile.
    private function wholeChangeOf(PushedHead $pushed, ChangeSource $source): ?Change
    {
        try {
            $change = $this->queries->dispatch(new WholeChangeAt($source, $pushed->change, $pushed->head))->last(HandledStamp::class)?->getResult();
            // Boundary: any failure of the read (a clone that lacks the head, a git error, the bus's wrapper of either) leaves the head unmeasured, because a size that could not be read must never let a head start, and a later tick reads it again.
        } catch (Throwable $failure) {
            $this->logger->warning('Could not read the whole change of a pushed head, so it is not measured and stays unstarted until a later tick reads it.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'exception' => $failure]);

            return null;
        }

        return $change instanceof Change && $change->commits->head->equals($pushed->head) ? $change : null;
    }

    // The hand-over of exactly this commit and its record in one transaction, so a head never leaves the lane without the size a reader looks for, and a head a push replaced is never touched.
    private function requestedSplit(PushedHead $pushed, PushedHeadSize $size, int $limit): PushedHeadScreening
    {
        try {
            $waits = $this->heads->atomically(fn (): bool => $this->handedOverNow($pushed) ? $this->recordedSplit($pushed, $size, $limit) : $this->heads->isHandedOver($pushed));
        } catch (UniqueConstraintViolationException) {
            // Another turn queued a head of the change first, so nothing is decided from this one's older view and the next tick screens again.
            return PushedHeadScreening::Unread;
        }

        return $waits ? PushedHeadScreening::PastSplitTier : PushedHeadScreening::Unread;
    }

    // The conditional write comes first and decides, so of two screenings at once only the one that handed the entry over records it. A change without an entry (its head went back or is in review) gets one, because a head no entry shows would wait with nobody told.
    private function handedOverNow(PushedHead $pushed): bool
    {
        if ($this->heads->handOverCommit($pushed, $this->clock->now())) {
            return true;
        }

        if ($this->heads->queued($pushed->project, $pushed->change) instanceof ReviewLaneHead) {
            return false;
        }

        $this->heads->queueUnlessQueued($pushed, $this->clock->now());

        return $this->heads->handOverCommit($pushed, $this->clock->now());
    }

    private function recordedSplit(PushedHead $pushed, PushedHeadSize $size, int $limit): bool
    {
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadSplitRequested, $this->payload($pushed, $size, $limit), $pushed->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The split request of a head past the size limit was not recorded, so the head stays queued and the next tick requests it again.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }

    // Never while the entry names another commit, because a push then replaced the head, whatever it measures, nor while the head still waits for its split, because the Maintainer has it, also after the limit rose.
    private function allowed(PushedHead $pushed, PushedHeadSize $size, int $limit): PushedHeadScreening
    {
        $queued = $this->heads->queued($pushed->project, $pushed->change);
        if ($queued instanceof ReviewLaneHead && $queued->head !== $pushed->head->hash) {
            return PushedHeadScreening::Unread;
        }

        $newest = $this->newestRowOf($pushed)?->event->kind;
        if (LedgerEventKind::HeadSplitRequested === $newest && $queued?->handedOverAt instanceof DateTimeImmutable) {
            return PushedHeadScreening::PastSplitTier;
        }

        if (LedgerEventKind::HeadSized !== $newest) {
            $this->recordWithin($pushed, $size, $limit);
        }

        return PushedHeadScreening::Within;
    }

    private function recordWithin(PushedHead $pushed, PushedHeadSize $size, int $limit): void
    {
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadSized, $this->payload($pushed, $size, $limit), $pushed->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The size of a pushed head within the limit was not recorded, so the next tick measures it again.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'reason' => $recorded->failure]);
        }
    }

    private function payload(PushedHead $pushed, PushedHeadSize $size, int $limit): string
    {
        return json_encode(['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'characters' => $size->characters, 'limit' => $limit, 'task' => $this->issues->issueOf($pushed->project, $pushed->change)], JSON_THROW_ON_ERROR);
    }
}
