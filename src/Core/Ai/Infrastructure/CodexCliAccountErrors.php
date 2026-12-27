<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;

// By the same closed set of the CLI's messages as CompletedCodexTurn and the same cooldowns as AccountPlatform, so an account error cools the account alike wherever its CLI ran.
final readonly class CodexCliAccountErrors implements CodexAccountErrors
{
    public function __construct(
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function coolDownAfter(Account $account, string $error, DateTimeImmutable $jobStartedAt): RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null
    {
        $failure = Provider::Codex === $account->provider ? CodexAccountFailure::of($error) : null;
        if (!$failure instanceof CodexAccountFailure) {
            return null;
        }

        $this->logger->warning('Account {account} failed.', ['account' => $account->key(), 'failure' => $failure->value]);
        // A spent plan's limit comes without a reset of its own field, so the message goes along, which may name one; a lost login or a model outside the plan is a rejection.
        match ($failure) {
            CodexAccountFailure::UsageLimitReached => $this->cooldowns->coolDownUntilPlanResets($account, $error, $jobStartedAt),
            CodexAccountFailure::ModelNotInPlan, CodexAccountFailure::LoginLost => $this->cooldowns->coolDownRejected($account),
        };

        return match ($failure) {
            CodexAccountFailure::UsageLimitReached => $this->cooldowns->isCoolingDown($account) ? $failure->exception() : null,
            CodexAccountFailure::ModelNotInPlan, CodexAccountFailure::LoginLost => $this->rejectionOfTakenOut($account),
        };
    }

    // Read back, because the store logs a window it could not save instead of throwing.
    #[Override]
    public function rejectionOfTakenOut(Account $account): AuthenticationException|EveryAccountCoolingDown|null
    {
        return $this->cooldowns->isCoolingDown($account) ? $this->rejectionOf($account) : null;
    }

    #[Override]
    public function refreshTarget(): string
    {
        return CodexTokenRefresh::connectTarget();
    }

    // As AccountFailoverPlatform types a key rejected when the answer is read, because only a rejection of every account has nothing to wait for or to move to.
    private function rejectionOf(Account $account): AuthenticationException|EveryAccountCoolingDown
    {
        if ($this->cooldowns->isEveryAccountRejected($account->provider)) {
            return new EveryKeyRejected($account->provider);
        }

        $seconds = $this->cooldowns->secondsUntilAnAccountIsFree($account->provider);

        return 0 === $seconds ? new KeyRejected($account) : new EveryAccountCoolingDown($account->provider, $seconds);
    }
}
