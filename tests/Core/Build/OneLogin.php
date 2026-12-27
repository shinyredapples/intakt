<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\Provider;
use LogicException;

// A Claude Code account that is always free, because most tests of a build are not about its login.
final readonly class OneLogin implements AccountLogins
{
    public const string TOKEN = 'PLANT-build-login';

    public function __construct(private string $token = self::TOKEN)
    {
    }

    public function claudeCode(?string $except = null): AccountLogin
    {
        return new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), $this->token);
    }

    public function codex(?string $except = null): AccountLogin
    {
        throw new LogicException('A build job runs on Claude Code only.');
    }

    public function codexRefreshed(AccountLogin $expired): AccountLogin
    {
        throw new LogicException('A build job runs on Claude Code only.');
    }
}
