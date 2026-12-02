<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// One model's rates, so a changed rate shows on the page.
final readonly class ModelPrice
{
    public function __construct(
        public string $model,
        public string $rates,
    ) {
    }
}
