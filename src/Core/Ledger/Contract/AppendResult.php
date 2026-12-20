<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

#[Exclude]
final readonly class AppendResult
{
    private function __construct(
        public ?Uuid $id,
        public ?string $failure,
        private bool $lockedOut = false,
    ) {
    }

    public static function appended(Uuid $id): self
    {
        return new self($id, null);
    }

    public static function failed(string $reason): self
    {
        return new self(null, $reason);
    }

    // Said apart from other failures, because another writer's lock passes by itself and a caller may try the same write again later, while any other refusal stays.
    public static function lockedOut(string $reason): self
    {
        return new self(null, $reason, true);
    }

    public function succeeded(): bool
    {
        return null === $this->failure;
    }

    public function wasLockedOut(): bool
    {
        return $this->lockedOut;
    }
}
