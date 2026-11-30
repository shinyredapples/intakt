<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use RuntimeException;

// Apart from EveryAccountCoolingDown, because no wait enables an account: only the owner can set one's login.
final class NoAccountEnabled extends RuntimeException
{
    public function __construct(Provider $provider)
    {
        parent::__construct(sprintf('No account of provider "%s" is enabled.', $provider->value));
    }
}
