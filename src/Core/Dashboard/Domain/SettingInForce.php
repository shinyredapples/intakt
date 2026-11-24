<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

final readonly class SettingInForce
{
    public function __construct(
        public string $value,
        public SettingOrigin $origin,
    ) {
    }
}
