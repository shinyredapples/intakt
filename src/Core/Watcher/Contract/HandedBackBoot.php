<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\Domain\FailedBoot;

final readonly class HandedBackBoot
{
    public function __construct(
        // Holds text the head's own code can word (an install log, a server log), so whoever shows it treats it as untrusted.
        public string $reason,
        public DateTimeImmutable $at,
    ) {
    }

    // The one rule for every reader of the watcher's lines. Without a time to read the head again, because a failed boot that carries one waits for its retry and has no owner yet.
    public static function isRecordedBy(RecordedEvent $line): bool
    {
        $fields = PayloadFields::of($line);

        return LedgerEventKind::HeadRed === $line->event->kind && FailedBoot::CAUSE === $fields->text('cause') && $fields->lacks('read_again_at');
    }
}
