<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

interface AccountLogins
{
    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     */
    // The free account the ranking by measured room puts first, because a call in the app's own process takes it too.
    public function claudeCode(): AccountLogin;
}
