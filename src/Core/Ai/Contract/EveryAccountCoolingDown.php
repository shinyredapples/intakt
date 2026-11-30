<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use RuntimeException;

// Thrown before any call is sent, so a provider whose every account is out costs no request.
final class EveryAccountCoolingDown extends RuntimeException
{
    public private(set) bool $isInAStore = true;

    public function __construct(
        Provider $provider,
        public readonly int $secondsUntilAnAccountIsFree,
    ) {
        parent::__construct(sprintf('Every account of provider "%s" is cooling down.', $provider->value));
    }

    // A wait no account or pin window holds, because the stores refused the save or the window ended meanwhile: whoever reads the stores next sees the account free, so the catcher alone knows how long to wait.
    public static function inNoStore(Provider $provider, int $seconds): self
    {
        $out = new self($provider, $seconds);
        $out->isInAStore = false;

        return $out;
    }
}
