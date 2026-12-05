<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class StartRefused extends RuntimeException implements ReportableFailure
{
    public function __construct(
        public readonly StartDecision $decision,
    ) {
        parent::__construct(sprintf('Nothing new starts while the start gate answers "%s"; try again once it allows starts.', $decision->value));
    }
}
