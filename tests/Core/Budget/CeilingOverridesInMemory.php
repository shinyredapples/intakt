<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Override;

// Newest placement first, as the Doctrine store orders them, so a newer override that expires first hands over to the older one.
final class CeilingOverridesInMemory implements CeilingOverrides
{
    /** @var array<string, list<array{window: UsageWindow, ceiling: float, until: DateTimeImmutable}>> */
    private array $placements = [];

    public function place(Account $account, UsageWindow $window, float $ceiling, DateTimeImmutable $until): void
    {
        $this->placements[$account->key()] = [['window' => $window, 'ceiling' => $ceiling, 'until' => $until], ...$this->placements[$account->key()] ?? []];
    }

    #[Override]
    public function activeFor(Account $account, DateTimeImmutable $at): ActiveCeilingOverrides
    {
        $active = array_filter($this->placements[$account->key()] ?? [], static fn (array $placement): bool => $placement['until'] > $at);

        return new ActiveCeilingOverrides(array_values($active));
    }
}
