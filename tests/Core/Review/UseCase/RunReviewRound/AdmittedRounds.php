<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Budget\Contract\RoundAdmission;
use Override;

// No drained deploy runs in these tests, so every round is admitted.
final readonly class AdmittedRounds implements RoundAdmission
{
    #[Override]
    public function whileAdmitted(Closure $open): mixed
    {
        return $open();
    }
}
