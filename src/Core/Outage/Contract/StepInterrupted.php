<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

// The session id is the agent's own opaque id, never a path or a token, because the resume needs only that and the ledger is read on the dashboard.
final readonly class StepInterrupted
{
    public const string NETWORK_OUTAGE = 'network outage';

    public function __construct(
        public string $step,
        public ?string $session,
        public string $cause = self::NETWORK_OUTAGE,
    ) {
    }
}
