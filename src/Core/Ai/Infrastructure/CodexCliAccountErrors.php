<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Override;
use Psr\Log\LoggerInterface;

// By the same closed set of the CLI's messages as CompletedCodexTurn and the same cooldowns as AccountPlatform, so an account error cools the account alike wherever its CLI ran.
final readonly class CodexCliAccountErrors implements CodexAccountErrors
{
    public function __construct(
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function coolDownAfter(Account $account, string $error): bool
    {
        $failure = Provider::Codex === $account->provider ? CodexAccountFailure::of($error) : null;
        if (!$failure instanceof CodexAccountFailure) {
            return false;
        }

        $this->logger->warning('Account {account} failed.', ['account' => $account->key(), 'failure' => $failure->value]);
        // A spent plan's limit comes without a reset, so it waits for the plan's measured reset; a lost login or a model outside the plan is a rejection.
        match ($failure) {
            CodexAccountFailure::UsageLimitReached => $this->cooldowns->coolDownUntilPlanResets($account),
            CodexAccountFailure::ModelNotInPlan, CodexAccountFailure::LoginLost => $this->cooldowns->coolDownRejected($account),
        };

        return true;
    }

    #[Override]
    public function refreshTarget(): string
    {
        return CodexTokenRefresh::connectTarget();
    }
}
