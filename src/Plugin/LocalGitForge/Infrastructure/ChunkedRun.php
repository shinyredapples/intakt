<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use RuntimeException;

// Runs a sandbox step and reads each of its pipes at most CHUNK_BYTES at a time, handing every chunk on at once, because Symfony's Process reads a pipe that keeps delivering full chunks into one string before it calls a listener, so a step that writes as fast as the pipe takes it would grow the worker's memory by everything it writes.
final readonly class ChunkedRun
{
    public const int OUTPUT = 1;

    public const int ERRORS = 2;

    private const int CHUNK_BYTES = 8192;

    // A step's own exit code when the kernel ended it with a signal, as a shell reports it.
    private const int SIGNALLED = 128;

    private const int KILL = 9;

    // How long the run waits between looks at a step that closed its pipes but has not ended.
    private const int EXIT_POLL_MICROSECONDS = 10_000;

    // The step's exit code, or null when it passed its limit, on which its first process is killed at once.
    /**
     * @param Closure(int, string): void $onChunk called with OUTPUT or ERRORS and each chunk read from that pipe
     */
    public function exitCodeOf(SandboxStep $step, Closure $onChunk): ?int
    {
        $deadline = hrtime(true) + $step->seconds * 1_000_000_000;
        $process = proc_open($step->command, [0 => ['file', '/dev/null', 'r'], self::OUTPUT => ['pipe', 'w'], self::ERRORS => ['pipe', 'w']], $pipes, $step->directory, $step->environment);

        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('The probe step %s could not be started.', $step->command[0]));
        }

        $open = [self::OUTPUT => $pipes[self::OUTPUT], self::ERRORS => $pipes[self::ERRORS]];
        stream_set_blocking($open[self::OUTPUT], false);
        stream_set_blocking($open[self::ERRORS], false);

        while ([] !== $open) {
            $read = array_values($open);

            if (!$this->readable($read, $deadline)) {
                return $this->killed($process, $open);
            }

            foreach ($read as $pipe) {
                $open = $this->readFrom($pipe, $open, $onChunk);
            }
        }

        return $this->exitCodeAfter($process, $deadline);
    }

    // False once the limit has passed; an interrupted wait is read as nothing readable yet.
    /**
     * @param list<resource> $read
     */
    private function readable(array &$read, int $deadline): bool
    {
        $left = intdiv(max(0, $deadline - hrtime(true)), 1000);

        if (0 === $left) {
            return false;
        }

        $write = null;
        $except = null;

        if (false === @stream_select($read, $write, $except, intdiv($left, 1_000_000), $left % 1_000_000)) {
            $read = [];
        }

        return true;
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

    // One chunk at most, so a pipe that never runs dry is never read into one string; a pipe at its end is closed and dropped from the open ones.
    /**
     * @param resource                   $pipe
     * @param array<int, resource>       $open
     * @param Closure(int, string): void $onChunk
     *
     * @return array<int, resource>
     */
    private function readFrom($pipe, array $open, Closure $onChunk): array
    {
        $chunk = (string) fread($pipe, self::CHUNK_BYTES);
        $stream = (int) array_search($pipe, $open, true);

        if ('' !== $chunk) {
            $onChunk($stream, $chunk);
        } elseif (feof($pipe)) {
            fclose($pipe);
            unset($open[$stream]);
        }

        return $open;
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
