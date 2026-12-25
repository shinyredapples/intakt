<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use SensitiveParameter;
use SensitiveParameterValue;

// The login a job's CLI signs in to one host with, held by the job's proxy and never by the job: the job gets the gateway's address and a pass that is worth nothing anywhere else and ends with the job.
final readonly class EgressLogin
{
    public const string PROXY = 'egress-proxy';
    public const int PORT = 3129;
    public const string GATEWAY = 'http://'.self::PROXY.':3129';

    // One line of printable text, because the proxy sends it in a header; the message never quotes it.
    private const string USABLE = '/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/D';

    public string $pass;

    private SensitiveParameterValue $held;

    public function __construct(
        public string $host,
        #[SensitiveParameter]
        string $token,
    ) {
        $token = trim($token);

        if (1 !== preg_match(self::USABLE, $token)) {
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
