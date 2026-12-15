<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\UsageWindow;

// Every placement still in force at the read, newest first, so the guard can ask for the ceilings at any later instant of its forecast without a second read, and a newer placement that expires first hands over to the older one.
final readonly class ActiveCeilingOverrides
{
    /**
     * @param list<array{window: UsageWindow, ceiling: float, until: DateTimeImmutable}> $placements
     */
    public function __construct(
        private array $placements,
    ) {
    }

    /**
     * @param array<string, float> $configured
     *
     * @return array<string, float>
     */
    public function under(array $configured, DateTimeImmutable $at): array
    {
        $ceilings = $configured;
        foreach (UsageWindow::cases() as $window) {
            $placement = array_find($this->placements, static fn (array $placement): bool => $placement['window'] === $window && $placement['until'] > $at);
            if (null !== $placement) {
                $ceilings[$window->value] = $placement['ceiling'];
            }
        }

        return $ceilings;
    }

    // First in the list, because an override about to be placed is the newest of its window.
    public function withNewest(CeilingOverrideRecord $override): self
    {
        return new self([['window' => $override->usageWindow, 'ceiling' => $override->ceiling, 'until' => $override->until], ...$this->placements]);
    }

    /**
     * @return list<DateTimeImmutable>
     */
    public function expiries(): array
    {
        return array_column($this->placements, 'until');
    }
}
