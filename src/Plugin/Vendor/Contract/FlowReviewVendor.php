<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
use NoDiscard;

// Apart from Vendor, because only the Maintainer's weekly review needs it and every other implementation of Vendor would have to stub it.
interface FlowReviewVendor
{
    // Null when the model's answer is no valid one, because that is a failed session; its tokens are charged to the project either way.
    /**
     * @throws UsageNotRecorded
     * @throws ProviderRateLimited
     * @throws ProviderFailedTransiently
     * @throws VendorAccountOut
     * @throws VendorAccountBusy
     * @throws NoProviderLeft
     * @throws ProviderRejectedTheKey
     * @throws ProviderUnreachable
     */
    #[NoDiscard('an answer that is not read reviews nothing')]
    public function review(FlowReviewRequest $request): ?FlowReviewAnswer;
}
