<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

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

    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening
    {
        $pushed = new PushedHead($project, $change, $head);

        return $this->recordedAnswer($pushed) ?? $this->measured($pushed);
    }

    private function recordedAnswer(PushedHead $pushed): ?PushedHeadScreening
    {
        $rows = $this->ledger->readOfKindsMentioning(new Mentions($pushed->head->hash), LedgerEventKind::HeadSized, LedgerEventKind::HeadSplitRequested);
        $own = array_last(array_values(array_filter([...$rows], fn (RecordedEvent $row): bool => $this->names($row, $pushed))));

        return null === $own ? null : (LedgerEventKind::HeadSplitRequested === $own->event->kind ? PushedHeadScreening::PastSplitTier : PushedHeadScreening::Within);
    }

    private function names(RecordedEvent $row, PushedHead $pushed): bool
    {
        $fields = PayloadFields::of($row);

        return $pushed->project === $fields->text('project') && $pushed->change->value === $fields->text('change') && $pushed->head->hash === $fields->text('head');
    }

    // The forge is read before any write, so no transaction waits on it.
    private function measured(PushedHead $pushed): PushedHeadScreening
    {
        $change = $this->wholeChangeOf($pushed);
        if (!$change instanceof Change) {
            return PushedHeadScreening::Unread;
        }

        $size = PushedHeadSize::ofPatch($change->diff->patch);
        $limit = $this->limits->for($pushed->project)->characters;

        return $size->isPast($limit) ? $this->requestedSplit($pushed, $size, $limit) : $this->recordedWithin($pushed, $size, $limit);
    }

    // A read of another commit proves nothing about this one, because a push may have replaced it meanwhile.
    private function wholeChangeOf(PushedHead $pushed): ?Change
    {
        $project = $this->projects[$pushed->project] ?? null;
        if (null === $project) {
            $this->logger->warning('A pushed head of a project that is not watched is not measured, so it stays unstarted.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash]);

            return null;
        }

        try {
            $change = $this->queries->dispatch(new WholeChangeAt(new ChangeSource($project['repository'], $project['base']), $pushed->change, $pushed->head))->last(HandledStamp::class)?->getResult();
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
        $recorded = $this->heads->atomically(fn (): bool => $this->handedOver($pushed) && $this->recordedSplit($pushed, $size, $limit));

        return $recorded ? PushedHeadScreening::PastSplitTier : PushedHeadScreening::Unread;
    }

    // A change in review has no queued row, so only a row of another commit means the head was replaced.
    private function handedOver(PushedHead $pushed): bool
    {
        $queued = $this->heads->queued($pushed->project, $pushed->change);
        if (!$queued instanceof ReviewLaneHead) {
            return true;
        }

        if ($queued->head !== $pushed->head->hash) {
            return false;
        }

        $this->heads->handOverCommit($pushed, $this->clock->now());

        return true;
    }

    private function recordedSplit(PushedHead $pushed, PushedHeadSize $size, int $limit): bool
    {
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadSplitRequested, $this->payload($pushed, $size, $limit), $pushed->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The split request of a head past the size limit was not recorded, so the head stays queued and the next tick requests it again.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'reason' => $recorded->failure]);
        }

        return $recorded->succeeded();
    }

    private function recordedWithin(PushedHead $pushed, PushedHeadSize $size, int $limit): PushedHeadScreening
    {
        $recorded = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadSized, $this->payload($pushed, $size, $limit), $pushed->project));
        if (!$recorded->succeeded()) {
            $this->logger->warning('The size of a pushed head within the limit was not recorded, so the next tick measures it again.', ['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'reason' => $recorded->failure]);
        }

        return PushedHeadScreening::Within;
    }

    private function payload(PushedHead $pushed, PushedHeadSize $size, int $limit): string
    {
        return json_encode(['project' => $pushed->project, 'change' => $pushed->change->value, 'head' => $pushed->head->hash, 'characters' => $size->characters, 'limit' => $limit, 'task' => $this->issues->issueOf($pushed->project, $pushed->change)], JSON_THROW_ON_ERROR);
    }
}
