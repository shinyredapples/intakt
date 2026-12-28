<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use InvalidArgumentException;
use Override;
use SensitiveParameter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EnvironmentAccountLogins implements AccountLogins
{
    /** @var array<string, AccountLogin> */
    private array $logins;

    /**
     * @param array<string, string> $tokens
     */
    public function __construct(
        #[Autowire(param: AiServices::CLAUDE_CODE_TOKENS)]
        #[SensitiveParameter]
        array $tokens,
        private AccountCooldowns $cooldowns,
        private AccountRanking $ranking,
        private ClockInterface $clock,
        private EnabledAccounts $enabled,
        private CodexLogins $codexLogins,
    ) {
        $logins = [];
        // No plain tokens, because a trace prints the objects its frames were called with and everything they hold.
        foreach ($tokens as $name => $token) {
            // Trimmed, because the CLI could not sign in with a token that carries a trailing newline, nor with an emptied variable.
            $trimmed = trim($token);
            if ('' !== $trimmed) {
                $logins[$name] = new AccountLogin(new Account(Provider::ClaudeCode, $name), $trimmed);
            }
        }
        $this->logins = $logins;
    }

    #[Override]
    public function claudeCode(?string $except = null): AccountLogin
    {
        $accounts = array_map(static fn (AccountLogin $login): Account => $login->account, $this->logins);

        return $this->logins[$this->pickAmong(Provider::ClaudeCode, $accounts, $except)->name];
    }

    #[Override]
    public function codex(?string $except = null): AccountLogin
    {
        $account = $this->pickAmong(Provider::Codex, $this->codexAccountsWithALogin(), $except);

        return $this->codexLoginOf($account, $this->handedOver($account, fn (): string => $this->codexLogins->handedOver($account->name)));
    }

    // The same account and no new pick, because the usage of the run that met the expiry is settled on it.
    #[Override]
    public function codexRefreshed(AccountLogin $expired): AccountLogin
    {
        $account = $expired->account;
        if (Provider::Codex !== $account->provider) {
            throw new InvalidArgumentException(sprintf('Only a Codex login is refreshed, not the login of %s.', $account->key()));
        }

        return $this->codexLoginOf($account, $this->handedOver($account, fn (): string => $this->codexLogins->handedOverAfterExpiry($account->name, $expired->token())));
    }

    /**
     * @param array<string, Account> $accounts
     */
    private function pickAmong(Provider $provider, array $accounts, ?string $except): Account
    {
        $allowed = array_filter($accounts, static fn (Account $account): bool => $account->key() !== $except);
        // A wait for a call that must avoid an account also when no login is left at all, because NoAccountEnabled would spend the one retry that call has.
        if ([] === $allowed && null !== $except) {
            throw EveryAccountCoolingDown::besideTheRefusedOne($provider);
        }

        return new LoginPick($provider, $allowed, $this->cooldowns, $this->ranking, $this->clock)->account();
    }

    private function codexLoginOf(Account $account, #[SensitiveParameter] string $file): AccountLogin
    {
        return new AccountLogin($account, $file, CodexLogin::fromJson($file)->signIn());
    }

    // Only the accounts a call in the app's own process could use, because an enabled account without its kept login has no credential (ConfiguredAccountCredentials).
    /**
     * @return array<string, Account>
     */
    private function codexAccountsWithALogin(): array
    {
        $usable = array_filter($this->enabled->of(Provider::Codex), fn (Account $account): bool => $this->codexLogins->hasLogin($account->name));

        return array_column(array_map(static fn (Account $account): array => [$account->name, $account], $usable), 1, 0);
    }

    // A refused refresh takes the account out as AccountPlatform does for the same refusal in the app's own process, so the next pick skips it.
    /**
     * @param Closure(): string $handOver
     */
    private function handedOver(Account $account, Closure $handOver): string
    {
        try {
            return $handOver();
        } catch (AuthenticationException $refused) {
            $this->cooldowns->coolDownRejected($account);

            throw $refused;
        }
    }
}
