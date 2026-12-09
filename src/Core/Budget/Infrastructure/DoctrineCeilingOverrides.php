<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;

final readonly class DoctrineCeilingOverrides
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

    /**
     * @return array<string, float>
     */
    public function activeFor(Account $account, DateTimeImmutable $at): array
    {
        // One statement for every window, because an override committed between two reads would pair one window's old ceiling with the other's new one.
        /** @var list<array{usageWindow: UsageWindow, ceiling: float|int|string}> $rows */
        $rows = $this->entities->createQuery(
            'SELECT o.usageWindow, o.ceiling FROM '.CeilingOverrideRecord::class.' o'
            .' WHERE o.provider = :provider AND o.account = :account AND o.until > :at'
            .' AND NOT EXISTS (SELECT n.position FROM '.CeilingOverrideRecord::class.' n'
            .' WHERE n.provider = o.provider AND n.account = o.account AND n.usageWindow = o.usageWindow AND n.until > :at'
            .' AND (n.placedAt > o.placedAt OR (n.placedAt = o.placedAt AND n.position > o.position)))'
            .' ORDER BY o.usageWindow ASC',
        )
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->getArrayResult();

        $ceilings = [];
        foreach ($rows as $row) {
            $ceilings[$row['usageWindow']->value] = (float) $row['ceiling'];
        }

        return $ceilings;
    }
}
