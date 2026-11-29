<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// The suffixes a router reads as a routing policy instead of a router provider (Hugging Face's `:fastest`, `:cheapest` and `:preferred`, OpenRouter's `:nitro` and `:floor`). The router may route such a call to the provider whose pin cools, so it pins nothing (PinnedProvider::pinnedBy()): its 429 cools the account, and a fallback that names one keeps its listed place among the substitutes (TierPlatform).
enum RouterPolicy: string
{
    case Fastest = 'fastest';
    case Cheapest = 'cheapest';
    case Preferred = 'preferred';
    case Nitro = 'nitro';
    case Floor = 'floor';

    public static function isNamedBy(string $routerProvider): bool
    {
        return null !== self::tryFrom(strtolower($routerProvider));
    }
}
