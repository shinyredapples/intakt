<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\VendorLimit;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ContainerEnd
{
    /**
     * @param list<EgressRefusal> $egressRefusals
     */
    public function __construct(
        public JobEnd $end,
        public string $standardError,
        public string $mark,
        // Set by the egress proxy after the container is gone, because only the proxy's log holds them.
        public array $egressRefusals = [],
        public ?VendorLimit $vendorLimit = null,
        public bool $loginRejected = false,
    ) {
    }

    public function limitedBy(?VendorLimit $limit): self
    {
        return clone($this, ['vendorLimit' => $limit]);
    }

    public function withItsLoginRejected(): self
    {
        return clone($this, ['loginRejected' => true]);
    }

    /**
     * @param list<EgressRefusal> $refusals
     */
    public function withEgressRefusals(array $refusals): self
    {
        return clone($this, ['egressRefusals' => $refusals]);
    }
}
