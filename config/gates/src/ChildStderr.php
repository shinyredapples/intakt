<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because the parent must publish each gate's line the moment its child ends, a child's stderr waits here and goes out only while the stream takes it without blocking.
final class ChildStderr
{
    // Because a pipe takes a write of at most PIPE_BUF bytes whole or not at all, a line that size never leaves half of itself in a merged log.
    private const int LINE_BYTES = 4096;

    /** @var list<string> */
    private array $pending = [];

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
        if ('' === $errors) {
            return;
        }

        $tag = '['.$gate.'] ';
        $room = max(1, self::LINE_BYTES - strlen($tag) - 1);

        foreach (explode("\n", rtrim($errors, "\n")) as $line) {
            foreach ('' === $line ? [''] : str_split($line, $room) as $part) {
                $this->pending[] = $tag.$part."\n";
            }
        }
    }

    public function writeWhatFitsNow(): void
    {
        while ([] !== $this->pending && $this->takesAWriteNow()) {
            fwrite($this->stream, array_shift($this->pending));
        }
    }

    public function writeTheRest(): void
    {
        foreach ($this->pending as $line) {
            fwrite($this->stream, $line);
        }

        $this->pending = [];
    }

    private function takesAWriteNow(): bool
    {
        $read = [];
        $write = [$this->stream];
        $except = [];

        return 0 !== stream_select($read, $write, $except, 0);
    }
}
