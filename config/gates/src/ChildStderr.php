<?php

declare(strict_types=1);

namespace Intakt\Gates;

use RuntimeException;

// Because a log that merges stdout and stderr shares one pipe, a child's stderr written while gates still run could fill it and hold back the next gate's line; it waits here until every child has ended.
final class ChildStderr
{
    // Because a child may print a great deal, the queue keeps at most this much in memory and the rest in a temporary file.
    private const int MEMORY_BYTES = 2 * 1024 * 1024;

    /** @var ?resource */
    private mixed $pending = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly mixed $stream = STDERR,
    ) {
    }

    // Because the change's own code writes to a gate's stderr, each line names its gate and ends in a newline, so it can never pass for a gate line or run into the next one.
    public function queue(string $gate, string $errors): void
    {
        $length = strlen($errors);

        while ($length > 0 && "\n" === $errors[$length - 1]) {
            --$length;
        }

        $prefix = '['.$gate.'] ';
        $offset = 0;

        // Line by line into the temporary stream, so no list of copied lines is built in memory.
        while ($offset < $length) {
            $end = strpos($errors, "\n", $offset);
            $end = false === $end || $end > $length ? $length : $end;
            fwrite($this->pending(), $prefix.substr($errors, $offset, $end - $offset)."\n");
            $offset = $end + 1;
        }
    }

    public function writeAll(): void
    {
        if (null === $this->pending) {
            return;
        }

        rewind($this->pending);
        stream_copy_to_stream($this->pending, $this->stream);
        fclose($this->pending);
        $this->pending = null;
    }

    /**
     * @return resource
     */
    private function pending(): mixed
    {
        if (null === $this->pending) {
            $pending = fopen('php://temp/maxmemory:'.self::MEMORY_BYTES, 'w+');

            if (false === $pending) {
                throw new RuntimeException('Cannot open a temporary stream for the gates\' stderr.');
            }

            $this->pending = $pending;
        }

        return $this->pending;
    }
}
