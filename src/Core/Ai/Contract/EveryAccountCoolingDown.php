<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use RuntimeException;

// Thrown before any call is sent, so a provider whose every account is out costs no request.
final class EveryAccountCoolingDown extends RuntimeException
{
    public private(set) bool $isInAStore = true;

    public private(set) bool $isRateLimited = false;

    public function __construct(
        Provider $provider,
        public readonly int $secondsUntilAnAccountIsFree,
    ) {
        parent::__construct(sprintf('Every account of provider "%s" is cooling down.', $provider->value));
    }

    // For a call that must avoid an account and finds no other one it could use, because one of another name can be configured or get its login any time and until then the call waits like one whose accounts are all out.
    public static function besideTheRefusedOne(Provider $provider): self
    {
        return new self($provider, AccountCooldowns::LONGEST_SECONDS);
    }

    // While a pinned limit that no store saved still runs, so the catcher alone knows how long to wait.
    public static function inNoStore(Provider $provider, int $seconds): self
    {
        $out = new self($provider, $seconds);
        $out->isInAStore = false;

        return $out;
    }

    // Only when every account carries a provider's limit mark, read after the wait, so a catcher can tell a rate limit from an outage (issue #4437).
    public static function rateLimited(Provider $provider, int $seconds): self
    {
        $out = new self($provider, $seconds);
        $out->isRateLimited = true;

        return $out;
    }
}
