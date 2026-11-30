<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The token of one account, for a CLI that signs in outside the app's own process; the account goes with it, so the usage is recorded for the account that spent it. The token sits in a SensitiveParameterValue, so a dump of a trace whose frames were called with the login shows an empty object instead of it.
#[Exclude]
final readonly class AccountLogin
{
    private SensitiveParameterValue $held;

    public function __construct(
        public Account $account,
        #[SensitiveParameter]
        string $token,
    ) {
        $this->held = new SensitiveParameterValue($token);
    }

    public function token(): string
    {
        $token = $this->held->getValue();

        return is_string($token) ? $token : '';
    }
}
