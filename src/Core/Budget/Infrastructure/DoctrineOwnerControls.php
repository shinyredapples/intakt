<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\CeilingOverride;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\CeilingOverrides;
use Intakt\Core\Budget\Contract\DeployDrain;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\PlacedBy;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Throwable;

#[AsAlias(OwnerControls::class)]
#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineOwnerControls implements OwnerControls, CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
        private LockFactory $locks,
        #[Autowire(service: BudgetServices::DEPLOY_LOCKS)]
        private LockFactory $deployLocks,
    ) {
    }

    #[Override]
    public function pause(?DateTimeImmutable $until): void
    {
        $this->underTheLock(function () use ($until): void {
            if ([] === $this->standing(SharedHold::Pause)) {
                $this->place(SharedHold::Pause, $until, PlacedBy::Owner);
            }
        });
    }

    #[Override]
    public function resume(): void
    {
        $this->endAll(SharedHold::Pause);
    }

    #[Override]
    public function drain(): bool
    {
        return $this->underTheLock(function (): bool {
            if ([] !== $this->standing(SharedHold::Drain)) {
                return false;
            }

            $this->place(SharedHold::Drain, null, PlacedBy::Owner);

            return true;
        });
    }

    // A deploy's drain whose lock is free belongs to a process that is gone, because the lock is a file lock its processes hold until the last of them ends.
    #[Override]
    public function undrain(): bool
    {
        return $this->underTheLock(function (): bool {
            $this->endAll(SharedHold::Drain);
            if ([] === $this->standing(SharedHold::Drain, PlacedBy::Deploy)) {
                return false;
            }

            $running = $this->deployLocks->createLock(BudgetServices::DEPLOY_LOCK, null);
            if (!$running->acquire()) {
                return true;
            }

            try {
                $this->endAll(SharedHold::Drain, PlacedBy::Deploy);
            } finally {
                $running->release();
            }

            return false;
        });
    }

    // Under the lock a reviewer's start takes, so a reviewer admitted before this row is already running once the lock is free again; the end is counted from inside the lock, so a wait for it spends none of the drain's lifetime. One transaction ends a replaced deploy's row and places the new one, so no reader ever sees the install undrained between them.
    #[Override]
    public function drainForDeploy(int $seconds): ?DeployDrain
    {
        $running = $this->deployLocks->createLock(BudgetServices::DEPLOY_LOCK, null);
        if (!$running->acquire()) {
            return null;
        }

        try {
            return $this->underTheLock(fn (): DeployDrain => $this->entities->wrapInTransaction(function () use ($seconds, $running): DeployDrain {
                $this->endAll(SharedHold::Drain, PlacedBy::Deploy);
                $until = $this->clock->now()->modify(sprintf('+%d seconds', $seconds));

                return new DeployDrain($this->place(SharedHold::Drain, $until, PlacedBy::Deploy), $until, $running);
            }));
            // Boundary: the deploy lock, released when no drain came of it, so the next deploy is not refused; the failure is rethrown.
        } catch (Throwable $failure) {
            $running->release();

            throw $failure;
        }
    }

    #[Override]
    public function endDeploy(DeployDrain $drain): void
    {
        try {
            $record = $this->entities->find(OwnerHoldRecord::class, $drain->position);
            if ($record instanceof OwnerHoldRecord && !$record->endedAt instanceof DateTimeImmutable) {
                $record->end($this->clock->now());
                $this->entities->flush();
            }
        } finally {
            $drain->running->release();
        }
    }

    #[Override]
    public function overrideCeiling(CeilingOverride $override): void
    {
        $now = $this->clock->now();
        if ($override->percent <= 0.0 || $override->percent > 100.0) {
            throw CeilingOverrideRefused::percent($override->percent);
        }

        if ($override->until <= $now) {
            throw CeilingOverrideRefused::expiry();
        }

        $this->entities->persist(new CeilingOverrideRecord($override->account, $override->window, $override->percent, $override->until, $now, $this->lastSharedHold()));
        $this->entities->flush();
    }

    #[Override]
    public function drainedSince(): ?DateTimeImmutable
    {
        $placed = array_map(static fn (OwnerHoldRecord $record): DateTimeImmutable => $record->placedAt, $this->standing(SharedHold::Drain, placedBy: null));
        usort($placed, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return array_first($placed);
    }

    // Read each time, never kept, because a worker's process outlives the owner's next command; the newest override placed by now decides even once it expired, so an older one with a later expiry never comes back, and a replay of an earlier day never meets one placed after it.
    #[Override]
    public function of(Account $account, UsageWindow $window): ?float
    {
        $now = $this->clock->now();
        $latest = $this->entities->createQueryBuilder()
            ->select('override')
            ->from(CeilingOverrideRecord::class, 'override')
            ->where('override.provider = :provider')
            ->andWhere('override.account = :account')
            ->andWhere('override.window = :window')
            ->andWhere('override.placedAt <= :now')
            ->orderBy('override.position', 'DESC')
            ->setMaxResults(1)
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('window', $window)
            ->setParameter('now', $now, 'utc_datetime_immutable')
            ->getQuery()
            ->getOneOrNullResult();

        return $latest instanceof CeilingOverrideRecord && $latest->until > $now ? $latest->percent : null;
    }

    // A null placer reads the rows of every placer, because the drain's age counts from the first drain whoever placed it.
    /**
     * @return list<OwnerHoldRecord>
     */
    private function standing(SharedHold $hold, ?PlacedBy $placedBy = PlacedBy::Owner): array
    {
        $now = $this->clock->now();
        $criteria = $placedBy instanceof PlacedBy ? ['hold' => $hold, 'endedAt' => null, 'placedBy' => $placedBy] : ['hold' => $hold, 'endedAt' => null];
        $records = $this->entities->getRepository(OwnerHoldRecord::class)->findBy($criteria);

        return array_values(array_filter($records, static fn (OwnerHoldRecord $record): bool => $record->standsAt($now)));
    }

    private function place(SharedHold $hold, ?DateTimeImmutable $until, PlacedBy $placedBy): int
    {
        $record = new OwnerHoldRecord($hold, $this->clock->now(), $until, $placedBy);
        $this->entities->persist($record);
        $this->entities->flush();

        return $record->position;
    }

    /**
     * @template T
     *
     * @param Closure(): T $write
     *
     * @return T
     */
    private function underTheLock(Closure $write): mixed
    {
        $lock = $this->locks->createLock(BudgetServices::ADMISSION_LOCK);
        $lock->acquire(true);

        try {
            return $write();
        } finally {
            $lock->release();
        }
    }

    private function endAll(SharedHold $hold, ?PlacedBy $placedBy = PlacedBy::Owner): void
    {
        $now = $this->clock->now();
        foreach ($this->standing($hold, $placedBy) as $record) {
            $record->end($now);
        }

        $this->entities->flush();
    }

    private function lastSharedHold(): ?int
    {
        $last = $this->entities->createQueryBuilder()
            ->select('MAX(hold.position)')
            ->from(SharedHoldRecord::class, 'hold')
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($last) ? (int) $last : null;
    }
}
