<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use SensitiveParameter;
use SensitiveParameterValue;

// The value sits in a SensitiveParameterValue, because a trace prints the objects its frames were called with and everything they hold.
final readonly class InstallationToken
{
    private SensitiveParameterValue $held;

    public function __construct(
        #[SensitiveParameter]
        string $value,
        public DateTimeImmutable $expiresAt,
    ) {
        $this->held = new SensitiveParameterValue($value);
    }

    public function value(): string
    {
        $value = $this->held->getValue();

        return is_string($value) ? $value : '';
    }
}
