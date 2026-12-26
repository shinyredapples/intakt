<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Throwable;

// What a job's failure says about the account its CLI ran on, because the vendor moves the reviewer or lets it wait by that and not by how the job ended.
final readonly class JobAccountErrors
{
    public function __construct(
        private CodexAccountErrors $accountErrors,
        private AccountCooldowns $cooldowns,
        private LoggerInterface $logger,
    ) {
    }

    // Each message once, because the CLI writes one in both its error events and an unstored cooldown names no error that ends the search.
    /**
     * @param list<string> $errors
     *
     * @return ($failure is ReviewJobFailure ? ReviewJobFailure : ReviewJobFailure|UnreadableJobAnswer)
     */
    public function cooledDownAfter(Account $account, #[SensitiveParameter] array $errors, ReviewJobFailure|UnreadableJobAnswer $failure): ReviewJobFailure|UnreadableJobAnswer
    {
        return $this->carrying($account, $failure, function () use ($account, $errors) {
            foreach (array_unique($errors) as $error) {
                $accountError = $this->accountErrors->coolDownAfter($account, $error);
                if ($accountError instanceof Throwable) {
                    return $accountError;
                }
            }

            return null;
        });
    }

    // The refused refresh took the account out, so no message of the CLI is matched: only that rejection is named, typed as after a lost login.
    public function afterARefusedRefresh(CodexTokenExpired $expired): ReviewJobFailure
    {
        $account = $expired->login->account;

        return $this->carrying($account, $expired->failure, fn () => $this->accountErrors->rejectionOfTakenOut($account));
    }

    // Typed and cooled down as a platform's limit on a plan without a reset. Read back, because the store logs a window it could not save instead of throwing, and a reviewer that starts again would then meet the same account at once.
    /**
     * @return ($failure is ReviewJobFailure ? ReviewJobFailure : ReviewJobFailure|UnreadableJobAnswer)
     */
    public function afterASpentClaudeCodePlan(Account $account, #[SensitiveParameter] ?string $message, ReviewJobFailure|UnreadableJobAnswer $failure): ReviewJobFailure|UnreadableJobAnswer
    {
        return $this->carrying($account, $failure, function () use ($account, $message): ?RateLimitExceededException {
            new ReviewJobWarnings($this->logger)->ofASpentPlan($account);
            $this->cooldowns->coolDownUntilPlanResets($account, $message);

            return $this->cooldowns->isCoolingDown($account) ? new RateLimitExceededException(errorMessage: 'The Claude Code plan reached its usage limit.') : null;
        });
    }

    // A cooldown that cannot be written is logged and not thrown, because its exception would replace the job's failure and with it the usage and stage that settle the call; the account's next call meets the same error again.
    /**
     * @param Closure(): (RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null) $accountErrorOf
     *
     * @return ($failure is ReviewJobFailure ? ReviewJobFailure : ReviewJobFailure|UnreadableJobAnswer)
     */
    private function carrying(Account $account, ReviewJobFailure|UnreadableJobAnswer $failure, Closure $accountErrorOf): ReviewJobFailure|UnreadableJobAnswer
    {
        try {
            $accountError = $accountErrorOf();

            return $accountError instanceof Throwable ? ReviewJobFailure::onAccountError($failure, $accountError) : $failure;
            // Boundary: the job's failure, with its usage and stage, which the caller must get whatever the cooldown store does.
        } catch (Throwable $unwritten) {
            new ReviewJobWarnings($this->logger)->ofAnUnwrittenCooldown($account, $unwritten);

            return $failure;
        }
    }
}
