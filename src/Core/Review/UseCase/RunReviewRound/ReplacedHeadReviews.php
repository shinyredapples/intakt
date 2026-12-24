<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\DiscardQueuedRound;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

// Ends the reviewers of a round whose head was replaced before they call a model, because nobody waits for a verdict on that head and the call would still be paid.
final readonly class ReplacedHeadReviews
{
    public function __construct(
        private ReplacedHeads $heads,
        private ReviewerLeases $leases,
        private LiveRoundProgress $progress,
        private EntityManagerInterface $entities,
        private MessageBusInterface $commands,
        private LoggerInterface $logger,
    ) {
    }

    // False also for a proved move whose reviewer already finished or still runs for another worker, so its message goes on as for a current head.
    public function endedBeforeItsStart(string $reviewerId): bool
    {
        $round = $this->roundOf($reviewerId);

        if (null === $round || !$this->isProved($round) || !$this->leases->endWithReplacedHead($reviewerId)) {
            return false;
        }

        $this->progress->publishLatest($round['id']);
        $this->discardCheckoutOnceDone($reviewerId);

        return true;
    }

    // Asked again right before the call, because the head can be replaced while the brief is built or while a first call finds its session lost.
    public function endedInItsAttempt(RoundReviewer $reviewer): bool
    {
        $round = $this->roundOf($reviewer->id()->toRfc4122());

        if (null === $round || !$this->isProved($round)) {
            return false;
        }

        $this->leases->recordOutage($reviewer, RoundReviewer::HEAD_REPLACED);

        return true;
    }

    // Only the judging removes a round's checkout, and this round is never judged; only once every reviewer finished, because one may still read it.
    public function discardCheckoutOnceDone(string $reviewerId): void
    {
        $round = $this->roundOf($reviewerId);

        if (null !== $round && $round['ended'] && $round['done']) {
            $this->commands->dispatch(new DiscardQueuedRound(new QueuedRound($round['id']->toRfc4122(), $round['checkout'])));
        }
    }

    // A reviewer that already ended with this head is the kept proof, because a head that returns replaces the watcher's record while the round stays ended.
    /**
     * @param array{id: Uuid, checkout: string, ended: bool, done: bool} $round
     */
    private function isProved(array $round): bool
    {
        if ($round['ended']) {
            return true;
        }

        try {
            return $this->heads->wasReplaced($round['id']->toRfc4122());
        } catch (Exception $unreadable) {
            $this->logger->warning('Whether the head of round {round} was replaced could not be read; its reviewer runs.', ['round' => $round['id']->toRfc4122(), 'exception' => $unreadable]);

            return false;
        }
    }

    // As columns, because another worker may have changed the reviewers since this worker loaded them, and a loaded round would bring its whole diff; null for an unreadable round, because the reviewer then runs as for a current head.
    /**
     * @return array{id: Uuid, checkout: string, ended: bool, done: bool}|null
     */
    private function roundOf(string $reviewerId): ?array
    {
        try {
            /** @var list<array{id: Uuid, checkout: string, state: ReviewerState, failure: ?string}> $rows */
            $rows = $this->entities->createQuery(sprintf('SELECT round.id AS id, round.subject.checkoutRoot AS checkout, panelist.state AS state, panelist.failure AS failure FROM %s reviewer JOIN reviewer.round round JOIN round.reviewers panelist WHERE reviewer.id = :reviewer', RoundReviewer::class))
                ->setParameter('reviewer', $reviewerId, UuidType::NAME)
                ->getArrayResult();
        } catch (Exception $unreadable) {
            $this->logger->warning('The round of reviewer {reviewer} could not be read for a replaced head.', ['reviewer' => $reviewerId, 'exception' => $unreadable]);

            return null;
        }

        return [] === $rows ? null : [
            'id' => $rows[0]['id'],
            'checkout' => $rows[0]['checkout'],
            'ended' => array_any($rows, static fn (array $row): bool => ReviewerState::Blocked === $row['state'] && RoundReviewer::HEAD_REPLACED === $row['failure']),
            'done' => array_all($rows, static fn (array $row): bool => $row['state']->isFinished()),
        ];
    }
}
