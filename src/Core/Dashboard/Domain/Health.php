<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Broken pieces first, because the owner opens the page to find what fails.
final readonly class Health
{
    /**
     * @var list<HealthPiece>
     */
    public array $pieces;

    /**
     * @param list<HealthPiece> $pieces
     */
    public function __construct(array $pieces)
    {
        $broken = array_values(array_filter($pieces, static fn (HealthPiece $piece): bool => $piece->isBroken()));
        $others = array_values(array_filter($pieces, static fn (HealthPiece $piece): bool => !$piece->isBroken()));
        $this->pieces = [...$broken, ...$others];
    }

    public function brokenCount(): int
    {
        return count(array_filter($this->pieces, static fn (HealthPiece $piece): bool => $piece->isBroken()));
    }

    public function workingCount(): int
    {
        return count(array_filter($this->pieces, static fn (HealthPiece $piece): bool => PieceState::Working === $piece->state));
    }

    public function idleCount(): int
    {
        return count(array_filter($this->pieces, static fn (HealthPiece $piece): bool => PieceState::Idle === $piece->state));
    }
}
