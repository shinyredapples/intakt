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

    // Null when the provider's newest hand-off does not read back, because an older one no longer says where its calls last moved.
    public function latestHandOffOf(Provider $provider): ?AccountHandOff;
}
