<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeiling;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineCeilingOverrides implements CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    #[Override]
    public function place(CeilingOverrideRecord $override): void
    {
        $this->entities->persist($override);
        $this->entities->flush();
        $this->entities->detach($override);
    }

    // One statement reads the newest row of every window, so a write committed by another process can never pair one window's old ceiling with another's new one; the newest row decides even when an older one outlasts it.
    #[Override]
    public function activeFor(Account $account): array
    {
        $now = $this->clock->now();
        /** @var list<array{usageWindow: UsageWindow|string, ceiling: float|int|string, until: DateTimeImmutable}> $rows */
        $rows = $this->entities->createQuery(sprintf(
            'SELECT o.window AS usageWindow, o.ceiling AS ceiling, o.until AS until FROM %1$s o WHERE o.provider = :provider AND o.account = :account'
            .' AND o.position = (SELECT MAX(p.position) FROM %1$s p WHERE p.provider = o.provider AND p.account = o.account AND p.window = o.window)',
            CeilingOverrideRecord::class,
        ))
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->getResult();
        $latest = array_column(array_map(static fn (array $row): array => [...$row, 'usageWindow' => UsageWindow::from($row['usageWindow'] instanceof UsageWindow ? $row['usageWindow']->value : $row['usageWindow'])->value], $rows), null, 'usageWindow');
        $active = [];
        foreach (UsageWindow::cases() as $window) {
            $row = $latest[$window->value] ?? null;
            if (null !== $row && $row['until'] > $now) {
                $active[$window->value] = new ActiveCeiling((float) $row['ceiling'], $row['until']);
            }
        }

        return $active;
    }
}
