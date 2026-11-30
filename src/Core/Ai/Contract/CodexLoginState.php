<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// So a view can tell an account without a usable login from one that has it, without reading the kept login.
interface CodexLoginState
{
    public function hasLogin(string $account): bool;
}
