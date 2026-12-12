<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineCeilingOverrides implements CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    public function record(CeilingOverrideRecord $override): void
    {
        $this->entities->persist($override);
        $this->entities->flush();
        // The owner's command stores one override per run, so the row is not kept in the identity map.
        $this->entities->detach($override);
    }

    // The exact positions of the budget back-offs in effect at $at that the owner's decision sees, read before it; a later recordEndingBudgetBackOff() ends only these. Not a maximum, because a database can hand out a lower position to a back-off that commits after a higher one.
    /**
     * @return list<int>
     */
    public function budgetBackOffPositions(DateTimeImmutable $at): array
    {
        /** @var list<array{position: int|string}> $rows */
        $rows = $this->entities->createQuery(
            'SELECT h.position FROM '.SharedHoldRecord::class.' h WHERE h.hold = :hold AND h.until > :at',
        )
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['position'], $rows);
    }

    /**
     * @param list<int>       $positions
     * @param Closure(): bool $stillActive
     */
    // One transaction of the connection, so an end that fails rolls the override back too and the back-off stays; a budget back-off whose position was not read rests on a reading the owner's decision never saw, so it stays, and every other hold is left as it is. An override that expired while it was written lifts nothing, so $stillActive is asked twice: after the update, where the whole transaction is then undone and the override is stored alone, and after the commit, because a commit can stall past the expiry and only then make the override visible; the ended back-offs then get their own ends back. The result says whether the back-offs ended.
    public function recordEndingBudgetBackOff(CeilingOverrideRecord $override, array $positions, Closure $stillActive): bool
    {
        try {
            $ended = $this->entities->getConnection()->transactional(function () use ($override, $positions, $stillActive): array {
                $this->entities->persist($override);
                $this->entities->flush();
                $ended = $this->runningBudgetBackOffs($positions, $override->placedAt);
                $this->endBudgetBackOffs($positions, $override->placedAt);
                if (!$stillActive()) {
                    throw new OverrideExpiredWhileEnding();
                }

                return $ended;
            });
        } catch (OverrideExpiredWhileEnding) {
            $this->entities->detach($override);
            $this->record($override);

            return false;
            // Boundary: detaches the rolled-back override on any failure and rethrows it, because the database may give its position to the next override, which the entity manager then refuses as a second object of one identity.
        } catch (Throwable $failure) {
            $this->entities->detach($override);

            throw $failure;
        }

        $this->entities->detach($override);
        if (!$stillActive()) {
            $this->restoreBudgetBackOffs($ended, $override->placedAt);

            return false;
        }

        return true;
    }

    // Every placement still in force, not only the newest of each window, because the guard's forecast needs the older one that takes over when a newer one expires.
    #[Override]
    public function activeFor(Account $account, DateTimeImmutable $at): ActiveCeilingOverrides
    {
        // One statement for every window, because an override committed between two reads would pair one window's old ceiling with the other's new one.
        /** @var list<array{usageWindow: UsageWindow, ceiling: float|int|string, until: DateTimeImmutable}> $rows */
        $rows = $this->entities->createQuery(
            'SELECT o.usageWindow, o.ceiling, o.until FROM '.CeilingOverrideRecord::class.' o'
            .' WHERE o.provider = :provider AND o.account = :account AND o.placedAt <= :at AND o.until > :at'
            .' ORDER BY o.placedAt DESC, o.position DESC',
        )
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->getArrayResult();

        return new ActiveCeilingOverrides(array_map(static fn (array $row): array => ['window' => $row['usageWindow'], 'ceiling' => (float) $row['ceiling'], 'until' => $row['until']], $rows));
    }

    // The same rows the update below ends, with the end each had, read in its transaction so a restore puts back exactly what it changed.
    /**
     * @param list<int> $positions
     *
     * @return list<array{position: int|string, until: DateTimeImmutable}>
     */
    private function runningBudgetBackOffs(array $positions, DateTimeImmutable $placedAt): array
    {
        if ([] === $positions) {
            return [];
        }

        /** @var list<array{position: int|string, until: DateTimeImmutable}> $rows */
        $rows = $this->entities->createQuery(
            'SELECT h.position, h.until FROM '.SharedHoldRecord::class.' h'
            .' WHERE h.hold = :hold AND h.position IN (:positions) AND h.until > :placedAt',
        )
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('positions', $positions)
            ->setParameter('placedAt', $placedAt, 'utc_datetime_immutable')
            ->getArrayResult();

        return $rows;
    }

    // Only a back-off still running at the placement, so one that already ended keeps its own end.
    /**
     * @param list<int> $positions
     */
    private function endBudgetBackOffs(array $positions, DateTimeImmutable $placedAt): void
    {
        if ([] === $positions) {
            return;
        }

        $this->entities->createQuery(
            'UPDATE '.SharedHoldRecord::class.' h SET h.until = :placedAt'
            .' WHERE h.hold = :hold AND h.position IN (:positions) AND h.until > :placedAt',
        )
            ->setParameter('placedAt', $placedAt, 'utc_datetime_immutable')
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('positions', $positions)
            ->execute();
    }

    // Only a row still ended at the placement gets its end back, so an end another writer set since is kept.
    /**
     * @param list<array{position: int|string, until: DateTimeImmutable}> $ended
     */
    private function restoreBudgetBackOffs(array $ended, DateTimeImmutable $placedAt): void
    {
        $this->entities->getConnection()->transactional(function () use ($ended, $placedAt): void {
            foreach ($ended as $row) {
                $this->entities->createQuery(
                    'UPDATE '.SharedHoldRecord::class.' h SET h.until = :until'
                    .' WHERE h.hold = :hold AND h.position = :position AND h.until = :placedAt',
                )
                    ->setParameter('until', $row['until'], 'utc_datetime_immutable')
                    ->setParameter('hold', SharedHold::BudgetBackOff)
                    ->setParameter('position', (int) $row['position'])
                    ->setParameter('placedAt', $placedAt, 'utc_datetime_immutable')
                    ->execute();
            }
        });
    }
}
