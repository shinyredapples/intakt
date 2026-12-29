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
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountRanking;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface;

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
        private LoggerInterface $logger,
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
        return $this->loginOf($this->pickOf(Provider::ClaudeCode, $except));
    }

    #[Override]
    public function codex(?string $except = null): AccountLogin
    {
        return $this->loginOf($this->pickOf(Provider::Codex, $except));
    }

    #[Override]
    public function firstFreeOf(array $providers, string $except): ?AccountLogin
    {
        $accounts = array_merge(...array_map($this->usableAccountsOf(...), $providers));
        if ([] === $accounts) {
            return null;
        }

        $passedOver = [$except];

        while (true) {
            try {
                $account = new LoginPick($accounts[0]->provider, $accounts, $passedOver, $this->cooldowns, $this->ranking, $this->clock)->account();
            } catch (EveryAccountCoolingDown|EveryKeyRejected) {
                return null;
            }

            $login = $this->loginUnlessUnusable($account);
            if ($login instanceof AccountLogin) {
                return $login;
            }

            // Never tried again in this pick, because it still ranks first when no cooldown holds it.
            $passedOver[] = $account->key();
        }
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

    private function pickOf(Provider $provider, ?string $except): Account
    {
        $accounts = $this->usableAccountsOf($provider);

        // A wait for a call that must avoid an account also when no login is left at all, because NoAccountEnabled would spend the one retry that call has.
        if ([] === $accounts && null !== $except) {
            throw EveryAccountCoolingDown::besideTheRefusedOne($provider);
        }

        return new LoginPick($provider, $accounts, null === $except ? [] : [$except], $this->cooldowns, $this->ranking, $this->clock)->account();
    }

    // None for a provider without a login of its own to hand over. For Codex only the accounts a call in the app's own process could use, because an enabled account without its kept login has no credential (ConfiguredAccountCredentials).
    /**
     * @return list<Account>
     */
    private function usableAccountsOf(Provider $provider): array
    {
        return match ($provider) {
            Provider::ClaudeCode => array_values(array_map(static fn (AccountLogin $login): Account => $login->account, $this->logins)),
            Provider::Codex => array_values(array_filter($this->enabled->of(Provider::Codex), fn (Account $account): bool => $this->codexLogins->hasLogin($account->name))),
            default => [],
        };
    }

    // Null for an account whose login cannot be handed over now, because the accounts ranked behind it can still take the build.
    private function loginUnlessUnusable(Account $account): ?AccountLogin
    {
        try {
            return $this->loginOf($account);
        } catch (AuthenticationException) {
            // Not logged, because the rejection that took the account out is reported already.
            return null;
        } catch (CodexLoginUnusable|ExceptionInterface|IOException $unusable) {
            $this->logger->error('The login of {account} could not be handed over, so a build at its limit passes the account over.', ['account' => $account->key(), 'exception' => $unusable]);

            return null;
        }
    }

    private function loginOf(Account $account): AccountLogin
    {
        return Provider::Codex === $account->provider
            ? $this->codexLoginOf($account, $this->handedOver($account, fn (): string => $this->codexLogins->handedOver($account->name)))
            : $this->logins[$account->name];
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

    private function codexLoginOf(Account $account, #[SensitiveParameter] string $file): AccountLogin
    {
        return new AccountLogin($account, $file, CodexLogin::fromJson($file)->signIn());
    }
}
