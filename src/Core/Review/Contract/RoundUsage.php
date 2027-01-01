<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;
use Generator;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;

// Read the starts first because an ending can precede its start. Stream the endings because each can hold many usages.
final readonly class RoundUsage
{
    /**
     * @param iterable<UsageStarted>                $starts
     * @param iterable<UsageSettled|UsageUnsettled> $endings
     */
    public function __construct(
        public iterable $starts,
        public iterable $endings,
    ) {
    }

    /**
     * @param list<RecordedEvent|UsageStarted> $rows
     */
    public static function from(array $rows, LedgerPayloads $payloads): self
    {
        return self::decodedBy($rows, static fn (RecordedEvent $row): UsageStarted|UsageSettled|UsageUnsettled|null => self::of($row, $payloads));
    }

    /**
     * @param list<RecordedEvent|UsageStarted>                                        $rows
     * @param Closure(RecordedEvent): (UsageStarted|UsageSettled|UsageUnsettled|null) $decode
     */
    public static function decodedBy(array $rows, Closure $decode): self
    {
        return new self(self::startsIn($rows, $decode), self::endingsIn($rows, $decode));
    }

    // Leave other rows untouched because call discovery needs only starts and an unreadable start must not be tried again.
    public static function readStart(RecordedEvent $row, LedgerPayloads $payloads): RecordedEvent|UsageStarted|null
    {
        return 'started' === self::phaseOf($row) ? $payloads->of($row, UsageStarted::class) : $row;
    }

    // Check the phase first because an unsettled row also deserializes as settled.
    public static function of(RecordedEvent $row, LedgerPayloads $payloads): UsageStarted|UsageSettled|UsageUnsettled|null
    {
        $phase = self::phaseOf($row);

        return 'started' === $phase ? $payloads->of($row, UsageStarted::class) : self::endingOf($phase, $row, $payloads);
    }

    /**
     * @param list<RecordedEvent|UsageStarted>                                        $rows
     * @param Closure(RecordedEvent): (UsageStarted|UsageSettled|UsageUnsettled|null) $decode
     *
     * @return Generator<int, UsageStarted>
     */
    private static function startsIn(array $rows, Closure $decode): Generator
    {
        foreach ($rows as $row) {
            if ($row instanceof RecordedEvent && 'started' !== self::phaseOf($row)) {
                continue;
            }

            $start = $row instanceof UsageStarted ? $row : $decode($row);

            if ($start instanceof UsageStarted) {
                yield $start;
            }
        }
    }

    /**
     * @param list<RecordedEvent|UsageStarted>                                        $rows
     * @param Closure(RecordedEvent): (UsageStarted|UsageSettled|UsageUnsettled|null) $decode
     *
     * @return Generator<int, UsageSettled|UsageUnsettled>
     */
    private static function endingsIn(array $rows, Closure $decode): Generator
    {
        foreach ($rows as $row) {
            if ($row instanceof UsageStarted || 'started' === self::phaseOf($row)) {
                continue;
            }

            $ending = $decode($row);

            if ($ending instanceof UsageSettled || $ending instanceof UsageUnsettled) {
                yield $ending;
            }
        }
    }

    private static function phaseOf(RecordedEvent $row): ?string
    {
        $payload = json_decode($row->event->payload, true);

        return is_array($payload) && is_string($payload['phase'] ?? null) ? $payload['phase'] : null;
    }

    private static function endingOf(?string $phase, RecordedEvent $row, LedgerPayloads $payloads): UsageSettled|UsageUnsettled|null
    {
        return match ($phase) {
            'settled' => $payloads->of($row, UsageSettled::class),
            'unsettled' => $payloads->of($row, UsageUnsettled::class),
            default => null,
        };
    }
}
