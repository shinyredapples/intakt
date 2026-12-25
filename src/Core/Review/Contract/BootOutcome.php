<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A crash is an outcome like the others, because a boot step that throws would stop the review it only gates.
#[Exclude]
final readonly class BootOutcome
{
    private function __construct(
        public BootState $state,
        public string $reason,
        // Only a failed install has it set, because it is a failure like any other that may be tried again, never a crash.
        public bool $downloadRefused = false,
    ) {
    }

    public static function booted(): self
    {
        return new self(BootState::Booted, '');
    }

    public static function failed(string $reason): self
    {
        return new self(BootState::Failed, $reason);
    }

    public static function failedDownload(string $reason): self
    {
        return new self(BootState::Failed, $reason, downloadRefused: true);
    }

    public static function crashed(string $reason): self
    {
        return new self(BootState::Crashed, $reason);
    }

    // True when the same commit may answer otherwise a little later, because a crash is the boot step's fault and a refused download the registry's, and neither says anything lasting about the commit.
    public function isTemporary(): bool
    {
        return BootState::Crashed === $this->state || $this->downloadRefused;
    }

    public function withReason(string $reason): self
    {
        return clone ($this, ['reason' => $reason]);
    }
}
