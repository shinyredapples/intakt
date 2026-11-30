<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use SensitiveParameter;

final readonly class InstallationToken
{
    public function __construct(
        #[SensitiveParameter]
        public string $value,
        public DateTimeImmutable $expiresAt,
    ) {
    }

    // Without the value, because a trace prints the objects its frames were called with and everything they hold.
    /**
     * @return array{expiresAt: DateTimeImmutable}
     */
    public function __debugInfo(): array
    {
        return ['expiresAt' => $this->expiresAt];
    }
}
