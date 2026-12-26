<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

// Names a gates cache by the inputs of CI's own key and the platform, because PHP CS Fixer's cache signature leaves out the code of Intakt's fixers.
final readonly class GatesCacheKey
{
    // Raised when what an entry must hold changes, because an entry saved under the old rule would otherwise count as current. The first version kept entries without any analyser's result (#6011).
    public const string VERSION = 'v2';

    private function __construct(public string $value)
    {
    }

    // The listing is git's, which names each file with the hash of its bytes, so no file is read.
    public static function of(string $listing, string $platform): self
    {
        // Length-prefixed, because a path may hold any separator.
        return new self(hash('sha256', self::VERSION.':'.strlen($platform).':'.$platform.strlen($listing).':'.$listing));
    }
}
