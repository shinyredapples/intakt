<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Closure;
use DateTimeImmutable;

final readonly class HealthPiece
{
    private function __construct(
        public string $name,
        public PieceState $state,
        public string $detail,
        public ?string $fix = null,
        public ?DateTimeImmutable $since = null,
        public ?string $detailUrl = null,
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
        return clone($this, ['since' => $since]);
    }

    // Both texts, because a cause and a fix can each quote an answer from outside.
    /**
     * @param Closure(string): string $redact
     */
    public function redactedBy(Closure $redact): self
    {
        return clone($this, [
            'detail' => $redact($this->detail),
            'fix' => null === $this->fix ? null : $redact($this->fix),
        ]);
    }

    public function detailedAt(string $url): self
    {
        return clone($this, ['detailUrl' => $url]);
    }
}
