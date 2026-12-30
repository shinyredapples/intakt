<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use SensitiveParameter;
use SensitiveParameterValue;

// Held by the job's proxy and never by the job, because a job's commands can read whatever its CLI can: the job gets the gateway's address and a pass that is worth nothing elsewhere and ends with it.
final readonly class EgressLogin
{
    public const string PROXY = 'egress-proxy';
    public const int PORT = 3129;
    public const string GATEWAY = 'http://'.self::PROXY.':'.self::PORT;

    // One line of printable text, because the proxy sends it in a header; the message never quotes it.
    private const string USABLE = '/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/D';

    public string $pass;

    private SensitiveParameterValue $held;

    // An account only for a ChatGPT login, because its vendor takes a token only beside the account it is for.
    public function __construct(
        public string $host,
        #[SensitiveParameter]
        string $token,
        public ?string $chatGptAccount = null,
    ) {
        $token = trim($token);

        if (1 !== preg_match(self::USABLE, $token) || (null !== $chatGptAccount && 1 !== preg_match(self::USABLE, $chatGptAccount))) {
            throw JobRefused::forLogin();
        }

        $this->held = new SensitiveParameterValue($token);
        $this->pass = bin2hex(random_bytes(32));
    }

    public function token(): string
    {
        return $this->held->getValue();
    }
}
