<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// A value of its own and not the key alone, because a request no verdict raised is posted all the same, and a missing key would read as no request.
final readonly class PostedOwnerRequest
{
    public function __construct(
        // The raisedBy it was posted with, or null for a request at the end.
        public ?string $raisedBy,
    ) {
    }
}
