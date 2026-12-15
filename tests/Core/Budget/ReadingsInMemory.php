<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Override;
use Symfony\Component\Clock\ClockInterface;

// Keeps every reading as given, so a test can place one the Doctrine store would refuse, such as one whose reset has since passed, and an earlier one stays readable as of its own moment.
final class ReadingsInMemory implements MeasuredUse
{
    /** @var array<string, array<string, list<WindowUse>>> */
    private array $readings = [];

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    #[Override]
    public function record(WindowReading $reading): ReadingOutcome
    {
        $this->readings[$reading->account->key()][$reading->window->value][] = new WindowUse($reading->usage, $this->clock->now(), 0);

        return ReadingOutcome::Recorded;
    }

    #[Override]
    public function asOf(Account $account, UsageWindow $window, DateTimeImmutable $at): ?WindowUse
    {
        $cutoff = max($at, $this->clock->now());
        $kept = array_filter($this->readings[$account->key()][$window->value] ?? [], static fn (WindowUse $use): bool => $use->takenAt <= $cutoff);

        return $this->aged(array_last($kept), $at);
    }

    #[Override]
    public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse
    {
        return $this->aged(array_last($this->readings[$account->key()][$window->value] ?? []), $at ?? $this->clock->now());
    }

    private function aged(?WindowUse $kept, DateTimeImmutable $at): ?WindowUse
    {
        return $kept instanceof WindowUse ? new WindowUse($kept->usage, $kept->takenAt, $at->getTimestamp() - $kept->takenAt->getTimestamp()) : null;
    }
}
