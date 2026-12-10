<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use DomainException;
use Intakt\Core\Review\Contract\Verdict;

// Thrown instead of returning the refusal on a first try, so the review's one retry asks the same reviewer again; the refusal stands when no retry fits.
final class ApprovalWithoutRead extends DomainException
{
    public function __construct(
        public readonly Verdict $refusal,
    ) {
        parent::__construct('The reviewer approved without reading the change through the review tools.');
    }
}
