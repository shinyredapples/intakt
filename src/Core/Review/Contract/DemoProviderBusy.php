<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Stored as a reviewer's failure and thrown to the demo's caller, because a demo has nobody to wait five minutes for a provider's rate limit.
final class DemoProviderBusy extends RuntimeException implements ReportableFailure
{
    public const string IN_WORDS = 'the provider was busy (rate limited)';

    public function __construct()
    {
        parent::__construct('The provider is busy: it rate limited the demo reviewer, so the demo stopped instead of waiting. Try again in a minute, or add a key or account for another provider.');
    }
}
