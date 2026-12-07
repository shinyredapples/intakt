<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

final readonly class Delivery
{
    private function __construct(
        public string $notifier,
        public ?string $failure,
    ) {
    }

    public static function delivered(string $notifier): self
    {
        return new self($notifier, null);
    }

    public static function failed(string $notifier, string $reason): self
    {
        return new self($notifier, $reason);
    }

    public function confirmed(): bool
    {
        return null === $this->failure;
    }
}
