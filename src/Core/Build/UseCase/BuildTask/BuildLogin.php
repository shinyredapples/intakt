<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\Provider;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Asks only the accounts of the tier's own provider, because a vendor outside the tier must never be picked, not even while every account of it is out.
#[Exclude]
final readonly class BuildLogin
{
    public static function of(Provider $provider, AccountLogins $logins): AccountLogin
    {
        return Provider::Codex === $provider ? $logins->codex() : $logins->claudeCode();
    }
}
