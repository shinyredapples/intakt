<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because a log that merges stdout and stderr shares one pipe, a child's stderr written while gates still run could fill it and hold back the next gate's line; it waits here until every child has ended.
final class ChildStderr
{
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

        foreach (explode("\n", rtrim($errors, "\n")) as $line) {
            $this->pending[] = '['.$gate.'] '.$line."\n";
        }
    }

    public function writeAll(): void
    {
        foreach ($this->pending as $line) {
            fwrite($this->stream, $line);
        }

        $this->pending = [];
    }
}
