<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use NoDiscard;
use Symfony\AI\Platform\PlatformInterface;

interface FlowReviewer
{
    // Null for an answer that is no valid one, because the design counts it as a failed session that keeps nothing.
    /**
     * @param non-empty-string $model
     */
    #[NoDiscard('an answer that is not read reviews nothing')]
    public function review(FlowReviewRequest $request, PlatformInterface $platform, string $model): ?FlowReviewAnswer;
}
