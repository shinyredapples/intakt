<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Doctrine\DBAL\Exception\RetryableException;
use RuntimeException;

// Apart from the lock itself, because only the vendor knows that no model was asked, so the review can start again without paying for a call twice.
final class LockedBeforeTheCall extends RuntimeException
{
    public function __construct(public readonly RetryableException|UsageNotRecorded $lock)
    {
        parent::__construct('A database lock ended the review before a model was asked.', previous: $lock);
    }
}
