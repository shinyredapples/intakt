<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Infrastructure;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionUnknown;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Review\Contract\RoundStalls;
use Intakt\Core\Watcher\Contract\ReviewRoundEnds;
use Intakt\Core\Watcher\Domain\NoFreeReviewSlot;
use Intakt\Core\Watcher\Domain\ReviewSlotsMustBePositive;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// A round holds a slot from the commit of its start until the commit of its end: a stale round (its head moved or was refused) has ended, and so has one marked ended by its verdict, its failed judging, its pull request's close, its head's hand-over or its stall at its wait ceiling. Install-wide, because the reviewers review every project's heads.
final readonly class ReviewSlots implements ReviewRoundEnds
{
    public const string START_LOCK = DeployReviewAdmission::ROUND_START_LOCK;

    public function __construct(
        private EntityManagerInterface $entities,
        private LockFactory $locks,
        #[Autowire(param: LanesServices::REVIEW_SLOTS)]
        private int $slots,
        private RoundStalls $stalls,
        private DeployReviewAdmission $deploy,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($slots < 1) {
            throw ReviewSlotsMustBePositive::given($slots);
        }
    }

    public function free(): int
    {
        return max(0, $this->slots - $this->heldAfterStalls());
    }

    // Counted again under one install-wide lock held until the start has committed or rolled back, because two projects' ticks may each have been admitted into the last free slot. Tried without waiting, because a tick has a time budget and the head stays due for the next one.
    /**
     * @param Closure(): void $start
     *
     * @throws NoFreeReviewSlot
     */
    public function startInAFreeSlot(Closure $start): void
    {
        $lock = $this->locks->createLock(self::START_LOCK);

        if (!$lock->acquire(false)) {
            throw NoFreeReviewSlot::whileAnotherStartCounts();
        }

        try {
            // Read under the lock, because a deploy writes its mark under the same lock in the step that finds the install idle; a manual drain writes no mark, so the review lane goes on through it.
            if ($this->closedByADeploy()) {
                throw NoFreeReviewSlot::whileADeployRuns();
            }

            if ($this->free() < 1) {
                throw NoFreeReviewSlot::whileFull($this->slots);
            }

            $this->deploy->startUnderAHeldRoundStartLock($start);
        } finally {
            $lock->release();
        }
    }

    public function ended(string $roundId): void
    {
        $this->entities->createQueryBuilder()
            ->update(StartedRound::class, 'r')
            ->set('r.ended', ':ended')
            ->where('r.roundId = :round AND r.ended = :open')
            ->setParameter('ended', true)
            ->setParameter('open', false)
            ->setParameter('round', $roundId)
            ->getQuery()
            ->execute();
    }

    // Called in the listing's transaction, so the slot is free exactly when the listing that no longer names the pull request commits.
    /**
     * @param list<ChangeId> $open
     */
    public function endClosed(string $project, array $open): void
    {
        $openChanges = array_map(static fn (ChangeId $change): string => $change->value, $open);

        foreach ($this->holding($project) as $round) {
            if (!in_array($round['change'], $openChanges, true)) {
                $this->ended($round['roundId']);
            }
        }
    }

    // Called in the transaction that records the hand-over, so the slot is free exactly when the hand-over commits.
    public function endHandedOver(string $project, OpenChange $head): void
    {
        foreach ($this->holding($project) as $round) {
            if ($round['change'] === $head->id->value && $round['head'] === $head->head->hash) {
                $this->ended($round['roundId']);
            }
        }
    }

    // A mark or a deploy lock that cannot be read is a fault of the install and not of the head, so the start waits, as for a full install, and the head stays due instead of counting a failure; the reason is logged, as the wait itself is silent.
    private function closedByADeploy(): bool
    {
        try {
            return $this->deploy->closedByADeploy();
        } catch (ReviewAdmissionUnknown $unknown) {
            $this->logger->warning('A review round start waits: {reason}', ['reason' => $unknown->getMessage()]);

            throw NoFreeReviewSlot::whileDeployAdmissionIsUnknown($unknown);
        }
    }

    // A round past its wait ceiling is abandoned, as every door that waits for it gives up then; its end is committed before the count, each in its own transaction, so a round whose end fails keeps its slot and is asked again at the next count.
    private function heldAfterStalls(): int
    {
        /** @var list<string> $rounds */
        $rounds = $this->holders()->select('r.roundId')->getQuery()->getSingleColumnResult();
        $held = 0;

        foreach ($rounds as $round) {
            if ($this->stalls->pastItsWaitCeiling($round)) {
                $this->entities->getConnection()->transactional(fn () => $this->ended($round));
            } else {
                ++$held;
            }
        }

        return $held;
    }

    // Read as values and not as entities, because a loaded round would stay in the worker's entity manager and hide a later change of its row.
    /**
     * @return list<array{roundId: string, change: string, head: string}>
     */
    private function holding(string $project): array
    {
        /** @var list<array{roundId: string, change: string, head: string}> $rounds */
        $rounds = $this->holders()
            ->select('r.roundId', 'r.change', 'r.head')
            ->andWhere('r.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getArrayResult();

        return $rounds;
    }

    // The one rule for which rounds hold a slot, so the count and the ends it records look at the same rounds.
    private function holders(): QueryBuilder
    {
        return $this->entities->createQueryBuilder()
            ->from(StartedRound::class, 'r')
            ->where('r.stale = :fresh AND r.ended = :open')
            ->setParameter('fresh', false)
            ->setParameter('open', false);
    }
}
