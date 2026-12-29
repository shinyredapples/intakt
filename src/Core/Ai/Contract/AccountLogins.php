<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Symfony\AI\Platform\Exception\AuthenticationException;

interface AccountLogins
{
    // The free account the ranking by measured room puts first, because a call in the app's own process takes it too; never $except, the key of an account a review may not run on (AccountChoice) or a build just met the limit of.
    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     */
    public function claudeCode(?string $except = null): AccountLogin;

    // Picked as claudeCode() picks, among the enabled accounts with a kept login; its token is the account's whole auth.json, refreshed and copied as for a call in the app's own process, so a job never refreshes it. A refused refresh is thrown as the AuthenticationException, because the account is out then.
    /**
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     * @throws AuthenticationException
     */
    public function codex(?string $except = null): AccountLogin;

    // One ranking over the accounts of all these providers, so none of them comes first for its provider's sake; between accounts the ranking holds equal, the order of the providers decides, then the owner's. Null when no account but $except is free. An account whose login cannot be handed over is passed over, whatever the reason, so the next one is taken.
    /**
     * @param list<Provider> $providers
     */
    public function firstFreeOf(array $providers, string $except): ?AccountLogin;

    // The same account's kept login, refreshed under its lock whatever its age, because the backend called the access token of the copy expired before the age rule made it due; the kept login as it is when another caller refreshed it since the copy was handed over. A refused refresh is thrown as codex() throws it.
    /**
     * @throws AuthenticationException
     */
    public function codexRefreshed(AccountLogin $expired): AccountLogin;
}
