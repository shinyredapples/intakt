<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Closure;
use Psr\Log\AbstractLogger;
use Stringable;

// Remembers the first statement after a transaction begins and runs its closure once there, because DBAL logs a statement before it runs: the other side is synchronized at the SQL boundary, not at a point the code under test only approaches.
final class FirstStatementOfATransaction extends AbstractLogger
{
    private bool $inside = false;
    private ?string $first = null;

    /**
     * @param Closure(): void $atIt
     */
    public function __construct(private readonly Closure $atIt)
    {
    }

    public function first(): string
    {
        return $this->first ?? 'none';
    }

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (null !== $this->first) {
            return;
        }

        $sql = $context['sql'] ?? null;

        if (!is_string($sql)) {
            $this->inside = 'Beginning transaction' === (string) $message;

            return;
        }

        if (!$this->inside) {
            return;
        }

        $this->first = $sql;
        ($this->atIt)();
    }
}
