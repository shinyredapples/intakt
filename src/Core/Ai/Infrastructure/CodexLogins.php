<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

// Each account's login is kept here and only here; a call gets a read-only copy in a home of its own, so nothing a call writes reaches the kept login.
final readonly class CodexLogins implements CodexLoginState
{
    private const string LOGIN_FILE = 'auth.json';

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/codex')]
        private string $directory,
        private CodexTokenRefresh $refresh,
        private LockFactory $locks,
    ) {
    }

    // Under the account's lock, because a refresh replaces the refresh token and a second refresh with the old one would lose the login.
    public function handOver(string $account): string
    {
        $this->copiedUnderLock($account, fn (): CodexLogin => $this->refreshedIfDue($account));

        return $this->callHome($account);
    }

    // The copy's contents and not its home, because a review job gets the login as an input file of its own and never shares the call home. What the locked hand-over wrote, never the home read again, because a call can replace its copy once the lock is let go.
    public function handedOver(string $account): string
    {
        return $this->copiedUnderLock($account, fn (): CodexLogin => $this->refreshedIfDue($account));
    }

    // Under the same lock as a hand-over. Refreshed only while the kept login still holds the expired copy's access token, because a caller that met the same expiry first has replaced it already, and a refresh with the refresh token it rotated out would lose the login.
    public function handedOverAfterExpiry(string $account, #[SensitiveParameter] string $expiredCopy): string
    {
        return $this->copiedUnderLock($account, fn (): CodexLogin => $this->refreshedUnlessReplaced($account, CodexLogin::fromJson($expiredCopy)));
    }

    public function loginFile(string $account): string
    {
        $this->assertAccountName($account);

        return $this->directory.'/logins/'.$account.'/'.self::LOGIN_FILE;
    }

    // Read the way a call reads it, so a file a call would reject counts as no login.
    #[Override]
    public function hasLogin(string $account): bool
    {
        $this->assertAccountName($account);

        try {
            $this->stored($account);
        } catch (CodexLoginUnusable) {
            return false;
        }

        return true;
    }

    private function refreshedIfDue(string $account): CodexLogin
    {
        $login = $this->stored($account);
        $refreshed = $this->refresh->refreshedIfDue($login);

        return $refreshed instanceof CodexLogin ? $this->kept($account, $refreshed) : $login;
    }

    /**
     * @param Closure(): CodexLogin $current
     */
    private function copiedUnderLock(string $account, Closure $current): string
    {
        $this->assertAccountName($account);
        $lock = $this->locks->createLock(AiServices::CODEX_LOGIN_LOCK_PREFIX.$account);
        $lock->acquire(true);

        try {
            return $this->copyReadOnly($account, $current());
        } finally {
            $lock->release();
        }
    }

    // The name becomes a path and a lock key, so only a name an account can have is accepted.
    private function assertAccountName(string $account): void
    {
        if (1 !== preg_match(Account::NAME_PATTERN, $account)) {
            throw new CodexLoginUnusable('"'.$account.'" is no account name.');
        }
    }

    private function refreshedUnlessReplaced(string $account, CodexLogin $expired): CodexLogin
    {
        $login = $this->stored($account);

        return $login->hasTheAccessTokenOf($expired) ? $this->kept($account, $this->refresh->refreshed($login)) : $login;
    }

    private function stored(string $account): CodexLogin
    {
        $file = $this->loginFile($account);
        $json = is_file($file) ? file_get_contents($file) : false;

        if (false === $json) {
            throw new CodexLoginUnusable('Account "'.$account.'" has no Codex login: copy its auth.json to '.$file.'.');
        }

        return CodexLogin::fromJson($json);
    }

    private function kept(string $account, CodexLogin $refreshed): CodexLogin
    {
        $this->write($this->loginFile($account), $refreshed->json(), 0o600);

        return $refreshed;
    }

    private function copyReadOnly(string $account, CodexLogin $login): string
    {
        $json = $login->json();
        $this->write($this->callHome($account).'/'.self::LOGIN_FILE, $json, 0o400);

        return $json;
    }

    private function callHome(string $account): string
    {
        return $this->directory.'/homes/'.$account;
    }

    // The call can write its home, so a link it leaves for the home or the file must not redirect this write: a link home is removed, and a new file renamed over the path replaces a link instead of following it.
    private function write(string $file, string $contents, int $mode): void
    {
        $filesystem = new Filesystem();
        $directory = dirname($file);

        if (is_link($directory)) {
            $filesystem->remove($directory);
        }

        $filesystem->mkdir($directory, 0o700);
        $written = $filesystem->tempnam($directory, '.'.self::LOGIN_FILE.'.');
        $filesystem->appendToFile($written, $contents);
        $filesystem->chmod($written, $mode);
        $filesystem->rename($written, $file, true);
    }
}
