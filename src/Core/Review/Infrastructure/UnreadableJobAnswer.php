<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use RuntimeException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

// Not a ReviewJobFailed, because a CLI that exited cleanly without an answer is an unreadable verdict, which the vendor tries again in a new job.
final class UnreadableJobAnswer extends RuntimeException implements ReportableFailure
{
    public ReviewJobStage $stage {
        get => ReviewJobStage::AfterTheCli;
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public function __construct(private readonly Provider $provider, public readonly array $usage = [])
    {
        parent::__construct(sprintf('The reviewer\'s CLI %s gave no answer the review job can read.', $provider->value));
    }

    // Key-safe, because the reason holds only Intakt's words and the provider's name, never the answer, which can echo a key.
    public function asUnreadableVerdict(): VerdictUnreadable
    {
        return VerdictUnreadable::becauseKeySafe(sprintf('the CLI %s in the review job exited without an answer it could read.', $this->provider->value));
    }
}
