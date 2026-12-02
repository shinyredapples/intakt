<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class StartRefused extends RuntimeException implements ReportableFailure
{
    public function __construct(
        public readonly StartDecision $decision,
    ) {
        parent::__construct(sprintf('Nothing new starts while the start gate answers "%s"; try again once it allows starts.', $decision->value));
    }

    // Through every previous exception, because a refusal deep in a nested dispatch reaches the caller wrapped once per bus.
    public static function foundIn(Throwable $failure): bool
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return true;
            }
        }

        return false;
    }
}
