<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// The reviewer gave no answer in its job, so a round records a failed reviewer, never an approval; the words are Intakt's own, because the message may carry a reason a CLI wrote.
final class ReviewJobFailed extends RuntimeException implements ReportableFailure
{
    public function __construct(string $message, public readonly string $inWords)
    {
        parent::__construct($message);
    }
}
