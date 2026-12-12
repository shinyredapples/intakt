<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use NoDiscard;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineCeilingOverrides implements CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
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
     * @param list<int> $positions
     */
    // One transaction, so an end that fails rolls the override back too and the back-off stays.
    // A budget back-off whose position was not read rests on a reading the owner's decision never saw, so it stays.
    // One clock read after the update, because an override that expired meanwhile must not end a back-off; it is then stored alone.
    // No later read or restore, because only a write stalled past the caller's margin can expire after that read, an accepted limit.
    #[NoDiscard]
    public function recordEndingBudgetBackOff(CeilingOverrideRecord $override, array $positions): bool
    {
        try {
            $ended = $this->entities->getConnection()->transactional(fn (): bool => $this->insertEndingBudgetBackOffs($override, $positions));
        } catch (CeilingOverrideExpiredDuringWrite) {
            $this->entities->detach($override);
            $this->record($this->freshCopyOf($override));

            return false;
            // Boundary: detaches the rolled-back override on any failure and rethrows it, because the database may give its position to the next override, which the entity manager then refuses as a second object of one identity.
        } catch (Throwable $failure) {
            $this->entities->detach($override);

            throw $failure;
        }

        $this->entities->detach($override);

        return $ended;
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

    /**
     * @param list<int> $positions
     *
     * @throws CeilingOverrideExpiredDuringWrite
     */
    private function insertEndingBudgetBackOffs(CeilingOverrideRecord $override, array $positions): bool
    {
        $this->entities->persist($override);
        $this->entities->flush();
        $ended = $this->endBudgetBackOffs($positions, $override->placedAt);
        if ($this->clock->now() >= $override->until) {
            throw CeilingOverrideExpiredDuringWrite::rollBack();
        }

        return $ended > 0;
    }

    // Only a back-off still running at the placement, so one that already ended keeps its own end.
    /**
     * @param list<int> $positions
     */
    private function endBudgetBackOffs(array $positions, DateTimeImmutable $placedAt): int
    {
        if ([] === $positions) {
            return 0;
        }

        return (int) $this->entities->createQuery(
            'UPDATE '.SharedHoldRecord::class.' h SET h.until = :placedAt'
            .' WHERE h.hold = :hold AND h.position IN (:positions) AND h.until > :placedAt',
        )
            ->setParameter('placedAt', $placedAt, 'utc_datetime_immutable')
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('positions', $positions)
            ->execute();
    }

    // A new object, because the rolled-back one keeps the position the database handed out and never stored.
    private function freshCopyOf(CeilingOverrideRecord $override): CeilingOverrideRecord
    {
        return new CeilingOverrideRecord(new Account($override->provider, $override->account), $override->usageWindow, $override->ceiling, $override->until, $override->placedAt);
    }
}
