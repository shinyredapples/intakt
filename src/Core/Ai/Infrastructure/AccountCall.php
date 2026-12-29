<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// One model call as AccountFailoverPlatform sends it, kept together because a limit read from an answer sends the same call again to the next ranked account; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final readonly class AccountCall
{
    /**
     * @param non-empty-string|Model     $model
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public function __construct(
        private string|Model $model,
        private array|string|object $input,
        public array $options,
        public SendFailures $failures,
        public ?string $routerProvider,
    ) {
    }

    // Null when every account failed while sending. A loop of its own, because Symfony AI's main branch no longer has FailoverPlatform and its replacement, FailoverProvider, hands on the provider's own error (upstream/ai-failover-platform-deferred-rate-limit/REPORT.md).
    /**
     * @param non-empty-array<string, AccountPlatform> $accounts
     */
    public function firstAnswer(array $accounts): ?DeferredResult
    {
        foreach ($accounts as $account) {
            $answer = $this->sentTo($account);
            if ($answer instanceof DeferredResult) {
                return $answer;
            }
        }

        return null;
    }

    private function sentTo(AccountPlatform $account): DeferredResult|false
    {
        try {
            return $account->invoke($this->model, $this->input, $this->options);
            // Boundary: any failure while sending leaves the call to the next account, because AccountPlatform has already logged and recorded what the provider threw.
        } catch (Throwable) {
            return false;
        }
    }
}
