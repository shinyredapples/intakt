<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Ai\Contract\Provider;

interface AccountPicks
{
    // A failed write is logged and never thrown, because a pick that is not recorded must not stop the call it describes.
    public function record(AccountPick $pick): void;

    // Null when the provider's newest pick does not read back, because an older pick no longer says what the ranking last decided.
    public function latestOf(Provider $provider): ?AccountPick;

    // A failed write is logged and never thrown, because a hand-off that is not recorded must not stop the call that moved.
    public function recordHandOff(AccountHandOff $handOff): void;

    // The newest hand-off away from an account of the provider; null when it does not read back, like the pick.
    public function latestHandOffOf(Provider $provider): ?AccountHandOff;
}
