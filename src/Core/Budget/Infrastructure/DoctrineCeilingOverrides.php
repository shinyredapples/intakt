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

    // The bound a later recordEndingBudgetBackOff() ends up to, read before the owner's decision; 0 when no budget back-off was ever placed, which ends none, since positions start at 1.
    public function budgetBackOffPosition(): int
    {
        $position = $this->entities->createQuery(
            'SELECT MAX(h.position) FROM '.SharedHoldRecord::class.' h WHERE h.hold = :hold',
        )
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->getSingleScalarResult();

        return is_numeric($position) ? (int) $position : 0;
    }

    // One transaction of the connection, so an end that fails rolls the override back too and the back-off stays; a budget back-off placed after the bound was read rests on a reading the owner's decision never saw, so it stays, and every other hold is left as it is.
    public function recordEndingBudgetBackOff(CeilingOverrideRecord $override, int $upToPosition): void
    {
        try {
            $this->entities->getConnection()->transactional(function () use ($override, $upToPosition): void {
                $this->entities->persist($override);
                $this->entities->flush();
                $this->endBudgetBackOffsUpTo($upToPosition, $override->placedAt);
            });
            // Boundary: detaches the rolled-back override on any failure and rethrows it, because the database may give its position to the next override, which the entity manager then refuses as a second object of one identity.
        } catch (Throwable $failure) {
            $this->entities->detach($override);

            throw $failure;
        }

        $this->entities->detach($override);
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

    // Only a back-off still running at the placement, so one that already ended keeps its own end.
    private function endBudgetBackOffsUpTo(int $upToPosition, DateTimeImmutable $placedAt): void
    {
        $this->entities->createQuery(
            'UPDATE '.SharedHoldRecord::class.' h SET h.until = :placedAt'
            .' WHERE h.hold = :hold AND h.position <= :upTo AND h.until > :placedAt',
        )
            ->setParameter('placedAt', $placedAt, 'utc_datetime_immutable')
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('upTo', $upToPosition)
            ->execute();
    }
}
