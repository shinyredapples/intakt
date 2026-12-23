<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Closure;
use Generator;

// Through proc_open, because Symfony Process reads on inside one call while git prints faster than PHP reads, so what it hands on is as large as the output.
final readonly class GitStream
{
    // The build script's bound on its own bundle step, so a crafted pack cannot hold the job's end.
    public const int SECONDS = 30;

    private const int PIECE = 65536;

    // After a failed wait that found nothing to read, so a wait that fails for good does not spin until the deadline.
    private const int PAUSE_MICROSECONDS = 10_000;

    // The errors file takes what git says about a failure, because the read itself answers only that it failed.
    public function __construct(private int $seconds = self::SECONDS, private string $errorsFile = '/dev/null')
    {
    }

    // Git is killed once the reader refuses its output, so output of any size never sits in memory whole.
    /**
     * @template T
     *
     * @param Closure(iterable<string>): (T|null) $reader
     *
     * @return T|null
     */
    public function read(GitCall $call, string $input, Closure $reader): mixed
    {
        // A file as git's input, because a pipe would need writing while git's output is read.
        $file = tmpfile();

        if (false === $file || strlen($input) !== fwrite($file, $input) || !rewind($file)) {
            return null;
        }

        $deadline = hrtime(true) + $this->seconds * 1_000_000_000;
        $process = @proc_open($this->commandOf($call), [$file, ['pipe', 'w'], ['file', $this->errorsFile, 'w']], $pipes, $call->directory, $this->environmentOf($call));

        if (false === $process) {
            return null;
        }

        try {
            $pieces = $this->piecesOf($pipes[1], $deadline);
            $read = $reader($pieces);
            // Nothing for a reader that stopped early, also where there was nothing to read, because it never saw how the output ended.
            $whole = null !== $read && !$pieces->valid() && true === $pieces->getReturn();

            return $whole && $this->succeeded($process, $deadline) ? $read : null;
        } finally {
            $this->end($process, $pipes[1]);
        }
    }

    // Through env, because proc_open leaves out a variable with an empty value, and git refuses a missing GIT_CONFIG_VALUE.
    /**
     * @return list<string>
     */
    private function commandOf(GitCall $call): array
    {
        $empty = array_keys($this->environmentOf($call), '', true);

        return ['/usr/bin/env', '--', ...array_map(static fn (string $name): string => $name.'=', $empty), ...$call->command];
    }

    // Without names PHP stores as integers, because proc_open reads them as no names, and inherited only what getenv() lists, which leaves out names with a dot, a space or a bracket; git reads none of them.
    /**
     * @return array<string, string>
     */
    private function environmentOf(GitCall $call): array
    {
        $variables = [];
        foreach (array_replace(getenv(), iterator_to_array($call->environment)) as $name => $value) {
            if ($this->staysAName($name) && is_string($value)) {
                $variables[$name] = $value;
            }
        }

        return $variables;
    }

    private function staysAName(int|string $key): bool
    {
        return is_string($key);
    }

    // Read on after a wait that failed, because a signal that stops the worker interrupts it while the command is still healthy; the output is non-blocking, so a read returns at once with what is there.
    /**
     * @param resource $output
     *
     * @return Generator<int, string, mixed, bool>
     */
    private function piecesOf($output, int $deadline): Generator
    {
        stream_set_blocking($output, false);

        while (!feof($output)) {
            $ready = [$output];
            $none = null;
            $left = $this->microsecondsUntil($deadline);

            // The time first, because output that is always ready would never let the wait run out.
            if (0 === $left) {
                return false;
            }

            $waited = @stream_select($ready, $none, $none, 0, $left);
            $piece = (string) fread($output, self::PIECE);

            if ('' !== $piece) {
                yield $piece;
            } elseif (false === $waited) {
                usleep(min($left, self::PAUSE_MICROSECONDS));
            }
        }

        return true;
    }

    private function microsecondsUntil(int $deadline): int
    {
        return max(0, intdiv($deadline - hrtime(true), 1000));
    }

    // Asked until the deadline, because the end of the output is not the end of the command, and time first, because a reader may return after it.
    /**
     * @param resource $process
     */
    private function succeeded($process, int $deadline): bool
    {
        while (0 < $this->microsecondsUntil($deadline)) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return 0 === $status['exitcode'];
            }

            usleep(1000);
        }

        return false;
    }

    // Killed only while it runs, because the number of a process that ended may already be another one's.
    /**
     * @param resource $process
     * @param resource $output
     */
    private function end($process, $output): void
    {
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }

        fclose($output);
        proc_close($process);
    }
}
