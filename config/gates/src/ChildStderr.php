<?php

declare(strict_types=1);

namespace Intakt\Gates;

use RuntimeException;

// Because a log that merges stdout and stderr shares one pipe, a child's stderr written while gates still run could fill it and hold back the next gate's line; it waits here until every child has ended.
final class ChildStderr
{
    // Because a child may print a great deal, the queue keeps at most this much in memory and the rest in a temporary file.
    private const int MEMORY_BYTES = 1024 * 1024;

    // Because the lines are tagged only while they are written out, a single huge line or millions of short ones cost one read of this size at a time.
    private const int CHUNK_BYTES = 65536;

    /** @var ?resource */
    private mixed $pending = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly mixed $stream = STDERR,
    ) {
    }

    // Because the parent still has gates to report, the stderr is kept raw, behind the lengths of its gate name and of itself, so queueing is two writes however many lines it holds.
    public function queue(string $gate, string $errors): void
    {
        if ('' === $errors) {
            return;
        }

        fwrite($this->pending(), pack('NJ', strlen($gate), strlen($errors)).$gate);
        fwrite($this->pending(), $errors);
    }

    // Because the change's own code writes to a gate's stderr, each line names its gate and ends in a newline, so it can never pass for a gate line or run into the next one.
    public function writeAll(): void
    {
        if (null === $this->pending) {
            return;
        }

        rewind($this->pending);

        while (($header = $this->read(12)) !== '') {
            /** @var array{gate: int, errors: int} $lengths */
            $lengths = unpack('Ngate/Jerrors', $header);
            $this->writeTagged('['.$this->read($lengths['gate']).'] ', $lengths['errors']);
        }

        fclose($this->pending);
        $this->pending = null;
    }

    // A run of newlines is held until more text follows, so trailing newlines add no empty tagged line.
    private function writeTagged(string $prefix, int $length): void
    {
        $started = false;
        $newlines = 0;

        while ($length > 0) {
            $chunk = $this->read(min($length, self::CHUNK_BYTES));
            $length -= strlen($chunk);
            $out = '';

            foreach (preg_split('~(\n+)~', $chunk, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if ("\n" === $part[0]) {
                    $newlines += strlen($part);

                    continue;
                }

                if (!$started) {
                    $out .= str_repeat($prefix."\n", $newlines).$prefix;
                } elseif ($newlines > 0) {
                    $out .= "\n".str_repeat($prefix."\n", $newlines - 1).$prefix;
                }

                $out .= $part;
                $started = true;
                $newlines = 0;
            }

            fwrite($this->stream, $out);
        }

        if ($started) {
            fwrite($this->stream, "\n");
        }
    }

    private function read(int $bytes): string
    {
        $read = '';

        while (strlen($read) < $bytes && !feof($this->pending())) {
            $read .= (string) fread($this->pending(), $bytes - strlen($read));
        }

        return $read;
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
