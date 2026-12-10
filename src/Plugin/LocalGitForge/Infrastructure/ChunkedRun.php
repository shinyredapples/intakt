<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use RuntimeException;
use Throwable;

// Runs a sandbox step and reads each of its pipes at most CHUNK_BYTES at a time, handing every chunk on at once, because Symfony's Process reads a pipe that keeps delivering full chunks into one string before it calls a listener, so a step that writes as fast as the pipe takes it would grow the worker's memory by everything it writes.
final readonly class ChunkedRun
{
    public const int OUTPUT = 1;

    public const int ERRORS = 2;

    private const int CHUNK_BYTES = 8192;

    // Added to the signal's number for a step the kernel ended with a signal, because a shell reports such a step that way.
    private const int SIGNALLED = 128;

    private const int KILL = 9;

    // Between looks at a step that closed its pipes but has not ended, because proc_get_status() cannot wait for the exit, and after a failed wait for its pipes that found nothing to read, so a wait that fails for good does not spin.
    private const int EXIT_POLL_MICROSECONDS = 10_000;

    private const array STANDARD = [0 => ['file', '/dev/null', 'r'], self::OUTPUT => ['pipe', 'w'], self::ERRORS => ['pipe', 'w']];

    // Null when the step passed its limit, which is its own failure; its first process is then killed at once, because that ends the sandbox's PID namespace and every process the step started.
    /**
     * @param Closure(int, string): void $onChunk
     */
    public function exitCodeOf(SandboxStep $step, Closure $onChunk): ?int
    {
        $deadline = hrtime(true) + $step->seconds * 1_000_000_000;
        $descriptors = new WorkerDescriptors();
        $spec = $descriptors->closedIn(self::STANDARD);
        $restoreLimit = $descriptors->limitRaised();

        try {
            $process = proc_open($step->command, $spec, $pipes, $step->directory, $step->environment);
        } finally {
            $restoreLimit();
        }

        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('The probe step %s could not be started.', $step->command[0]));
        }

        $open = [self::OUTPUT => $pipes[self::OUTPUT], self::ERRORS => $pipes[self::ERRORS]];
        stream_set_blocking($open[self::OUTPUT], false);
        stream_set_blocking($open[self::ERRORS], false);

        try {
            if (!$this->readUntilClosed($open, $deadline, $onChunk)) {
                return $this->killed($process, $open);
            }
            // Boundary: a listener's failure must not leave the step running past its limit, so the step is killed and the failure rethrown.
        } catch (Throwable $failure) {
            $this->killed($process, $open);

            throw $failure;
        }

        return $this->exitCodeAfter($process, $deadline);
    }

    // False once the limit has passed, with the pipes still open. Only a pass that offered every pipe without a wait and read nothing pauses, so a failed wait does not spin while the step is quiet, and a step that keeps writing is read at full speed.
    /**
     * @param array<int, resource>       $open
     * @param Closure(int, string): void $onChunk
     */
    private function readUntilClosed(array &$open, int $deadline, Closure $onChunk): bool
    {
        while ([] !== $open) {
            $read = array_values($open);
            $waited = $this->waited($read, $deadline);

            if (null === $waited) {
                return false;
            }

            if (!$this->readEach($read, $open, $onChunk) && !$waited) {
                usleep(min(intdiv(max(0, $deadline - hrtime(true)), 1000), self::EXIT_POLL_MICROSECONDS));
            }
        }

        return true;
    }

    // Null once the limit has passed. False after a failed wait, interrupted or permanent (a descriptor at or above FD_SETSIZE), with every open pipe offered, because the pipes are non-blocking: a read returns at once with what is there, and a finished pipe still reaches its end.
    /**
     * @param list<resource> $read
     */
    private function waited(array &$read, int $deadline): ?bool
    {
        $left = intdiv(max(0, $deadline - hrtime(true)), 1000);

        if (0 === $left) {
            return null;
        }

        $write = null;
        $except = null;

        $all = $read;

        if (false === @stream_select($read, $write, $except, intdiv($left, 1_000_000), $left % 1_000_000)) {
            $read = $all;

            return false;
        }

        return true;
    }

    // True when any pipe gave a chunk or reached its end, because only a pass that moved nothing may pause.
    /**
     * @param list<resource>             $read
     * @param array<int, resource>       $open
     * @param Closure(int, string): void $onChunk
     */
    private function readEach(array $read, array &$open, Closure $onChunk): bool
    {
        $moved = false;

        foreach ($read as $pipe) {
            $moved = $this->readFrom($pipe, $open, $onChunk) || $moved;
        }

        return $moved;
    }

    /**
     * @param resource             $process
     * @param array<int, resource> $open
     */
    private function killed($process, array $open): null
    {
        proc_terminate($process, self::KILL);

        foreach ($open as $pipe) {
            fclose($pipe);
        }

        proc_close($process);

        return null;
    }

    // One chunk at most, so a pipe that never runs dry is never read into one string; a pipe at its end is closed and dropped from the open ones. True when it read a chunk or reached the end.
    /**
     * @param resource                   $pipe
     * @param array<int, resource>       $open
     * @param Closure(int, string): void $onChunk
     */
    private function readFrom($pipe, array &$open, Closure $onChunk): bool
    {
        $chunk = (string) fread($pipe, self::CHUNK_BYTES);
        $stream = (int) array_search($pipe, $open, true);

        if ('' !== $chunk) {
            $onChunk($stream, $chunk);

            return true;
        }

        if (!feof($pipe)) {
            return false;
        }

        fclose($pipe);
        unset($open[$stream]);

        return true;
    }

    // After the pipes closed, because a step can close them and go on running; its limit still holds.
    /**
     * @param resource $process
     */
    private function exitCodeAfter($process, int $deadline): ?int
    {
        $status = proc_get_status($process);

        while ($status['running']) {
            if (hrtime(true) >= $deadline) {
                return $this->killed($process, []);
            }

            usleep(self::EXIT_POLL_MICROSECONDS);
            $status = proc_get_status($process);
        }

        proc_close($process);

        return $status['signaled'] ? self::SIGNALLED + $status['termsig'] : $status['exitcode'];
    }
}
