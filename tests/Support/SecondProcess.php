<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Closure;
use RuntimeException;
use Throwable;

// A forked process with marks in a folder of its own: the lock holder must be able to commit independently while the other connection is blocked, which one process running both sides in turn cannot do. Fork it before either side takes a lock, because a forked child shares its parent's view of the locks SQLite holds.
final class SecondProcess
{
    private const float LONGEST_WAIT = 10.0;
    private const string OUTCOME = 'outcome';

    private bool $ended = false;

    private function __construct(private readonly string $folder, private readonly int $id)
    {
    }

    /**
     * @param Closure(self): string $work
     */
    public static function forked(Closure $work): self
    {
        $folder = sys_get_temp_dir().'/intakt-second-process-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $id = pcntl_fork();

        if (-1 === $id) {
            throw new RuntimeException('The second process could not be forked.');
        }

        if (0 === $id) {
            new self($folder, posix_getpid())->run($work);
        }

        return new self($folder, $id);
    }

    public function mark(string $name): void
    {
        touch($this->folder.'/'.$name);
    }

    // A longer limit is only for a side that must outlast slow work of the other, because a mark that never comes holds the run for the whole limit.
    public function waitFor(string $name, float $seconds = self::LONGEST_WAIT): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);

        while (!is_file($this->folder.'/'.$name)) {
            if (hrtime(true) > $deadline) {
                // Only the parent stops the child, because the child hands this failure to the parent as its outcome.
                if ($this->id !== posix_getpid()) {
                    $this->stop();
                }

                throw new RuntimeException(sprintf('The mark "%s" never came.', $name));
            }

            usleep(5_000);
        }
    }

    // Returns early when the process ends, so a side that fails at once is seen failing while the other still holds its lock.
    public function waitForItsEndAtMost(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);

        while (!$this->hasEnded() && hrtime(true) < $deadline) {
            usleep(5_000);
        }
    }

    // A failure comes as its class and message, because an exception object cannot cross from the forked process; the wait is bounded, because a child that stalls after its last mark would hang the run.
    public function outcome(): string
    {
        $this->waitForItsEndAtMost(self::LONGEST_WAIT);

        if (!$this->hasEnded()) {
            $this->stop();

            throw new RuntimeException(sprintf('The second process did not end within %d seconds.', (int) self::LONGEST_WAIT));
        }

        $file = $this->folder.'/'.self::OUTCOME;
        $outcome = is_file($file) ? (string) file_get_contents($file) : null;
        $this->removeFolder();

        return $outcome ?? throw new RuntimeException('The second process ended without an outcome.');
    }

    // For a failing test: a parent operation that threw never reaches outcome(), and the child must still be reaped and its folder removed.
    public function abandon(): void
    {
        if (!$this->hasEnded()) {
            $this->stop();

            return;
        }

        $this->removeFolder();
    }

    /**
     * @param Closure(self): string $work
     */
    private function run(Closure $work): never
    {
        try {
            $outcome = $work($this);
            // Boundary: hands any failure to the parent as the outcome, because the child must end here whatever happened.
        } catch (Throwable $failure) {
            $outcome = $failure::class.': '.$failure->getMessage();
        }

        file_put_contents($this->folder.'/'.self::OUTCOME, $outcome);

        // Killed rather than exited, because an exit would run the destructors of the parent's connections and the rest of the test run in this copy.
        posix_kill($this->id, SIGKILL);

        exit(1);
    }

    // -1 means the process can no longer be waited for (already reaped, or not a child), so it counts as ended rather than polled forever.
    private function hasEnded(): bool
    {
        $status = 0;
        $this->ended = $this->ended || 0 !== pcntl_waitpid($this->id, $status, WNOHANG);

        return $this->ended;
    }

    private function stop(): void
    {
        posix_kill($this->id, SIGKILL);
        $status = 0;
        pcntl_waitpid($this->id, $status);
        $this->ended = true;
        $this->removeFolder();
    }

    private function removeFolder(): void
    {
        if (!is_dir($this->folder)) {
            return;
        }

        $marks = glob($this->folder.'/*');
        array_map(unlink(...), false === $marks ? [] : $marks);
        rmdir($this->folder);
    }
}
