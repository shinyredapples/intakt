<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

// Names a gates cache by the inputs of CI's own key and the platform, because PHP CS Fixer's cache signature leaves out the code of Intakt's fixers.
final readonly class GatesCacheKey
{
    private function __construct(public string $value)
    {
    }

    // The listing is git's, which names each file with the hash of its bytes, so no file is read.
    public static function of(string $listing, string $platform): self
    {
        // Length-prefixed, because a path may hold any separator.
        return new self(hash('sha256', strlen($platform).':'.$platform.strlen($listing).':'.$listing));
    }
}
