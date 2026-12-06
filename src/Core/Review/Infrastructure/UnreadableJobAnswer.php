<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

// Not a ReviewJobFailed, because a CLI that exited cleanly without an answer keeps the handling of any ended agent until part 2 of the issue decides it.
final class UnreadableJobAnswer extends RuntimeException implements ReportableFailure
{
    public ReviewJobStage $stage {
        get => ReviewJobStage::AfterTheCli;
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public function __construct(Provider $provider, public readonly array $usage = [])
    {
        parent::__construct(sprintf('The reviewer\'s CLI %s gave no answer the review job can read.', $provider->value));
    }
}
