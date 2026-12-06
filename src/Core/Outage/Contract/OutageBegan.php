<?php

declare(strict_types=1);

namespace Intakt\Core\Outage\Contract;

use DateTimeImmutable;
use Intakt\Core\Outage\Domain\OutageState;

// The offline state goes on the ledger with the step it stopped, because nothing else stores it and the watcher that ends the outage reads it from there.
final readonly class OutageBegan
{
    // One subject for every outage row, so the open outage is read as the newest row of each kind through the subject index, never as the whole history.
    public const string SUBJECT = 'outage';

    public function __construct(
        public string $step,
        public ?string $session,
        public Reachability $reachability,
        public DateTimeImmutable $since,
        public string $cause = StepInterrupted::NETWORK_OUTAGE,
    ) {
    }

    public static function offline(StepInterrupted $step, DateTimeImmutable $now): self
    {
        $state = new OutageState(Reachability::Offline, $now);

        return new self($step->step, $step->session, $state->reachability, $state->since);
    }
}
