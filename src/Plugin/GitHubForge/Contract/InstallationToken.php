<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use SensitiveParameter;
use SensitiveParameterValue;

// The value sits in a SensitiveParameterValue, because a trace prints the objects its frames were called with and everything they hold.
final class InstallationToken
{
    public string $value {
        get => $this->held->getValue();
    }

    private readonly SensitiveParameterValue $held;

    public function __construct(
        #[SensitiveParameter]
        string $value,
        public readonly DateTimeImmutable $expiresAt,
    ) {
        $this->held = new SensitiveParameterValue($value);
    }
}
