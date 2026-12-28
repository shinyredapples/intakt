<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Traversable;

// The token of one account, for a CLI that signs in outside the app's own process; the account goes with it, so the usage is recorded for the account that spent it. The token sits in a SensitiveParameterValue, so a dump of a trace whose frames were called with the login shows an empty object instead of it.
#[Exclude]
final readonly class AccountLogin
{
    private SensitiveParameterValue $held;

    // A sign-in only for a Codex login that names its account, because its token is a whole file no vendor takes as it is.
    public function __construct(
        public Account $account,
        #[SensitiveParameter]
        string $token,
        public ?CodexSignIn $codex = null,
    ) {
        $this->held = new SensitiveParameterValue($token);
    }

    public function token(): string
    {
        return $this->held->getValue();
    }

    // The whole login and each secret in it, because a job could hand back one token alone, which a search for the whole Codex file would miss.
    /**
     * @return Traversable<int, string>
     */
    public function secrets(): Traversable
    {
        yield $this->token();

        foreach ($this->codex ?? [] as $secret) {
            yield $secret;
        }
    }
}
