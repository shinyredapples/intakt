<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The account one review may not run on, and the one it went to last. An object the review's calls share and not a value they return, because a failed call returns nothing and its account must be known all the same.
#[Exclude]
final class AccountChoice
{
    // A call option, because the platform passes options through to the provider's accounts; AccountPlatform drops it before the call is sent.
    public const string OPTION = 'intakt_account_choice';

    // An account key; null while no call was sent and no review job's CLI may have run, because a run that asked no account has none a retry must avoid.
    public private(set) ?string $used = null;

    public function __construct(
        public readonly ?string $except = null,
    ) {
    }

    // Null for a review job without a login, because its provider needs none and no account was used.
    public function sentTo(?Account $account): void
    {
        $this->used = $account?->key();
    }

    /**
     * @return array<string, self>
     */
    public function asOption(): array
    {
        return [self::OPTION => $this];
    }
}
