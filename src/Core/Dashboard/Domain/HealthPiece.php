<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;

final readonly class HealthPiece
{
    private function __construct(
        public string $name,
        public PieceState $state,
        // What a working or idle piece shows, or the reason a broken one gives.
        public string $detail,
        public ?string $fix = null,
        public ?DateTimeImmutable $since = null,
    ) {
    }

    public static function working(string $name, string $detail): self
    {
        return new self($name, PieceState::Working, $detail);
    }

    public static function idle(string $name, string $detail): self
    {
        return new self($name, PieceState::Idle, $detail);
    }

    public static function broken(string $name, string $cause, ?string $fix = null): self
    {
        return new self($name, PieceState::Broken, $cause, $fix);
    }

    public function isBroken(): bool
    {
        return PieceState::Broken === $this->state;
    }

    public function since(?DateTimeImmutable $since): self
    {
        return new self($this->name, $this->state, $this->detail, $this->fix, $since);
    }

    public function withDetail(string $detail): self
    {
        return new self($this->name, $this->state, $detail, $this->fix, $this->since);
    }
}
