<?php

declare(strict_types=1);

namespace Intakt\Gates;

use RuntimeException;

// Because a log that merges stdout and stderr shares one pipe, a child's stderr written while gates still run could fill it and hold back the next gate's line; it waits here until every child has ended.
final class ChildStderr
{
    // Because a child may print a great deal, the queue keeps at most this much in memory and the rest in a file in the system temp directory, which a run cancelled by a signal can leave behind.
    private const int MEMORY_BYTES = 1024 * 1024;

    private const string SPILLING = 'php://temp/maxmemory:'.self::MEMORY_BYTES;

    // Because gates scan every file under the checked tree, a temp directory there leaves only memory, so past the bound the queue is written out early instead of spilling.
    private const string IN_MEMORY = 'php://memory';

    // Because the lines are tagged only while they are written out, a single huge line or millions of short ones cost one read of this size at a time.
    private const int CHUNK_BYTES = 65536;

    private const int HEADER_BYTES = 12;

    /** @var ?resource */
    private mixed $pending = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        private readonly mixed $stream = STDERR,
        private readonly string $spool = self::SPILLING,
    ) {
    }

    // Because a spill file under the checked tree would put the check's own diagnostics into the scan of the gates still running, it may only land outside it.
    /**
     * @param resource $stream
     */
    public static function keptOutside(string $root, mixed $stream = STDERR): self
    {
        $tree = realpath($root);
        $temp = realpath(sys_get_temp_dir());
        $inside = false !== $tree && (false === $temp || str_starts_with(rtrim($temp, '/').'/', rtrim($tree, '/').'/'));

        return new self($stream, $inside ? self::IN_MEMORY : self::SPILLING);
    }

    // Because the parent still has gates to report, the stderr is kept raw, behind the lengths of its gate name and of itself, so queueing is two writes however many lines it holds.
    public function queue(string $gate, string $errors): void
    {
        if ('' === $errors) {
            return;
        }

        $this->keep(pack('NJ', strlen($gate), strlen($errors)).$gate);
        $this->keep($errors);

        // Because a queue without a spill file would otherwise hold every gate's stderr in the parent's heap, it goes out while gates still run once it passes the bound.
        if (self::IN_MEMORY === $this->spool && ftell($this->pending()) > self::MEMORY_BYTES) {
            $this->writeAll();
        }
    }

    // Because the change's own code writes to a gate's stderr, each line names its gate and ends in a newline, so it can never pass for a gate line or run into the next one.
    public function writeAll(): void
    {
        $pending = $this->pending;

        if (null === $pending) {
            return;
        }

        rewind($pending);

        while ('' !== ($header = $this->read($pending, self::HEADER_BYTES))) {
            [$gate, $errors] = $this->lengths($header);
            $this->writeTagged($pending, '['.$this->exactly($pending, $gate).'] ', $errors);
        }

        fclose($pending);
        $this->pending = null;
    }

    // Because a full disk or a file-size limit can save only part of a record, whose header would then promise bytes that never come, a short write fails here.
    private function keep(string $bytes): void
    {
        if (strlen($bytes) !== fwrite($this->pending(), $bytes)) {
            throw new RuntimeException('Cannot keep the stderr of a gate in the temporary stream.');
        }
    }

    /**
     * @param resource $pending
     */
    private function read(mixed $pending, int $bytes): string
    {
        $read = '';

        while (strlen($read) < $bytes && !feof($pending)) {
            $read .= (string) fread($pending, max(1, $bytes - strlen($read)));
        }

        return $read;
    }

    /**
     * @return array{int, int}
     */
    private function lengths(string $header): array
    {
        $lengths = self::HEADER_BYTES === strlen($header) ? unpack('Ngate/Jerrors', $header) : false;

        if (!is_array($lengths) || !is_int($lengths['gate'] ?? null) || !is_int($lengths['errors'] ?? null)) {
            throw new RuntimeException('The temporary stream of the gates\' stderr is cut.');
        }

        return [$lengths['gate'], $lengths['errors']];
    }

    /**
     * @param resource $pending
     */
    private function exactly(mixed $pending, int $bytes): string
    {
        $read = $this->read($pending, $bytes);

        if (strlen($read) !== $bytes) {
            throw new RuntimeException('The temporary stream of the gates\' stderr is cut.');
        }

        return $read;
    }

    /**
     * @param resource $pending
     */
    private function writeTagged(mixed $pending, string $prefix, int $length): void
    {
        // Newlines at the end of a chunk are held until more text follows, so trailing newlines add no empty tagged line.
        $started = false;
        $newlines = 0;

        while ($length > 0) {
            $chunk = $this->exactly($pending, min($length, self::CHUNK_BYTES));
            $length -= strlen($chunk);
            $text = rtrim($chunk, "\n");

            if ('' === $text) {
                $newlines += strlen($chunk);

                continue;
            }

            fwrite($this->stream, $started ? '' : $prefix);
            $this->writeLineBreaks($prefix, $newlines);
            fwrite($this->stream, str_replace("\n", "\n".$prefix, $text));
            $started = true;
            $newlines = strlen($chunk) - strlen($text);
        }

        fwrite($this->stream, $started ? "\n" : '');
    }

    // Because the newlines held across chunks have no bound, their tagged empty lines go out in pieces of one chunk's lines.
    private function writeLineBreaks(string $prefix, int $count): void
    {
        while ($count > 0) {
            $lines = min($count, self::CHUNK_BYTES);
            fwrite($this->stream, str_repeat("\n".$prefix, $lines));
            $count -= $lines;
        }
    }

    /**
     * @return resource
     */
    private function pending(): mixed
    {
        if (null === $this->pending) {
            $pending = fopen($this->spool, 'w+');

            if (false === $pending) {
                throw new RuntimeException('Cannot open a temporary stream for the gates\' stderr.');
            }

            $this->pending = $pending;
        }

        return $this->pending;
    }
}
