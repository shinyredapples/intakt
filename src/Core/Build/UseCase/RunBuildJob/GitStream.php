<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Closure;
use Generator;
use Intakt\Core\Git\Contract\GitCall;

// Through proc_open, because Symfony Process reads on inside one call while git prints faster than PHP reads, so what it hands on is as large as the output.
final readonly class GitStream
{
    // The build script's bound on its own bundle step, so a crafted pack cannot hold the job's end.
    public const int SECONDS = 30;

    private const int PIECE = 65536;

    public function __construct(private int $seconds = self::SECONDS)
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

        $process = @proc_open($this->commandOf($call), [$file, ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, $call->directory, $this->environmentOf($call));

        if (false === $process) {
            return null;
        }

        $pieces = $this->piecesOf($pipes[1]);
        $read = $reader($pieces);
        $whole = null !== $read && !$pieces->valid() && true === $pieces->getReturn();

        if (!$whole) {
            proc_terminate($process, 9);
        }

        fclose($pipes[1]);

        return 0 === proc_close($process) && $whole ? $read : null;
    }

    // Through env, because proc_open leaves a variable with an empty value out, and git refuses a missing GIT_CONFIG_VALUE.
    /**
     * @return list<string>
     */
    private function commandOf(GitCall $call): array
    {
        $empty = array_keys([...$call->environment], '', true);

        return ['/usr/bin/env', ...array_map(static fn (string $name): string => $name.'=', $empty), ...$call->command];
    }

    /**
     * @return array<string, string>
     */
    private function environmentOf(GitCall $call): array
    {
        return array_filter([...getenv(), ...$call->environment], is_string(...));
    }

    /**
     * @param resource $output
     *
     * @return Generator<int, string, mixed, bool>
     */
    private function piecesOf($output): Generator
    {
        stream_set_blocking($output, false);
        $deadline = hrtime(true) + $this->seconds * 1_000_000_000;

        while (!feof($output)) {
            $ready = [$output];
            $none = null;
            $left = $this->microsecondsUntil($deadline);

            // The time first, because output that is always ready would never let the wait run out.
            if (0 === $left || 1 !== stream_select($ready, $none, $none, 0, $left)) {
                return false;
            }

            yield (string) fread($output, self::PIECE);
        }

        return true;
    }

    private function microsecondsUntil(int $deadline): int
    {
        return max(0, intdiv($deadline - hrtime(true), 1000));
    }
}
