<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Dashboard\Domain\HealthPiece;

// A kept login is never called working, because only a call proves it and Health makes none: a readable file can still hold tokens the vendor refuses.
final readonly class AccountLoginPieces
{
    public function __construct(
        private ListedAccounts $accounts,
        private CodexLoginState $logins,
        private AccountCooldowns $cooldowns,
    ) {
    }

    /**
     * @return list<HealthPiece>
     */
    public function now(): array
    {
        return array_map($this->pieceOf(...), $this->accounts->of(Provider::Codex));
    }

    private function pieceOf(Account $account): HealthPiece
    {
        $name = 'Account login: '.$account->name;
        $file = 'var/codex/logins/'.$account->name.'/auth.json';

        return match (true) {
            !$this->logins->hasLogin($account->name) => HealthPiece::broken($name, 'The account has no usable Codex login.', 'Copy its auth.json to '.$file.'.'),
            $this->cooldowns->isRejected($account) => HealthPiece::broken($name, 'The vendor refused this login on its last call.', 'Sign in again and copy the new auth.json to '.$file.'.'),
            default => HealthPiece::idle($name, 'A login is kept and is not waiting out a refusal. Health makes no call itself; bin/console intakt:codex:probe '.$account->name.' proves it with one call.'),
        };
    }
}
