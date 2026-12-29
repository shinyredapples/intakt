<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\BootState;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Holds the reason a head did not boot while main booted, because the ledger line and the send-back show it; the reason arrives already redacted from BootResults.
#[Exclude]
final readonly class FailedBoot
{
    // Written as the cause of the head_red line, so a reader tells a head that does not boot from red CI.
    public const string CAUSE = 'boot_failed';

    // As bin/instance words a hung boot whose server printed nothing; it is compared whole, because a server that exited, or one that logged anything, gave a definite answer that a second boot would only repeat (issue #5401).
    private const string EMPTY_LOG_TIMEOUT = 'no answer within 30 seconds: the server log is empty';

    public function __construct(
        public string $reason,
        // Taken from the boot's outcome and never read from the reason, because the head's own code can word a reason at any step (issue #5968).
        public bool $downloadRefused = false,
        // Only when the head was not booted for main's refused download or first silent timeout, because then nothing was learned about the head and its retry stays owed (issues #5991 and #6167).
        public bool $mainBootsAgain = false,
    ) {
    }

    // Null when main boots, because only then is the head's own boot asked. The record and not its outcome, because only the record knows whether main timed out before.
    public static function becauseOfMain(BootRecord $main): ?self
    {
        $outcome = $main->outcome();

        return match (true) {
            BootState::Booted === $outcome->state => null,
            $outcome->downloadRefused, $main->isFirstTimeout() => new self('main waits to be booted again, so the head was not booted again', mainBootsAgain: true),
            default => new self('main does not boot now, so the head was not booted again'),
        };
    }

    public static function of(BootOutcome $failed): self
    {
        return new self($failed->reason, $failed->downloadRefused);
    }

    public function isEmptyLogTimeout(): bool
    {
        return self::EMPTY_LOG_TIMEOUT === $this->reason;
    }

    // Both reasons, so whoever receives the head sees that it was tried again and what the last try said.
    public function notRecoveredBecause(string $why, int $retries): self
    {
        $tried = 1 === $retries ? 'its one retry' : sprintf('the last of its %d retries', $retries);

        return new self(sprintf('%s; %s did not recover it: %s', $this->reason, $tried, $why));
    }
}
