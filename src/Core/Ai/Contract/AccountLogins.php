<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Symfony\AI\Platform\Exception\AuthenticationException;

interface AccountLogins
{
    // The free account the ranking by measured room puts first, because a call in the app's own process takes it too.
    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     */
    public function claudeCode(): AccountLogin;

    // Picked as claudeCode() picks, among the enabled accounts with a kept login; its token is the account's whole auth.json, refreshed and copied as for a call in the app's own process, so a job never refreshes it. A refused refresh is thrown as the AuthenticationException, because the account is out then.
    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     * @throws AuthenticationException
     */
    public function codex(): AccountLogin;
}
