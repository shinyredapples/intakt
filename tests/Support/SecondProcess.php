<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Closure;
use RuntimeException;
use Throwable;

// A forked process with marks in a folder of its own, because SQLite makes a writer wait only for another process: one process cannot wait for itself. Fork it before either side takes a lock, because a forked child shares its parent's view of the locks SQLite holds.
final class SecondProcess
{
    private const float LONGEST_WAIT = 10.0;
    private const string OUTCOME = 'outcome';

    private ?int $status = null;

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

    public function waitFor(string $name): void
    {
        $deadline = hrtime(true) + (int) (self::LONGEST_WAIT * 1e9);

        while (!is_file($this->folder.'/'.$name)) {
            if (hrtime(true) > $deadline) {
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

    // What the work returned, or the failure it threw as its class and message.
    public function outcome(): string
    {
        while (!$this->hasEnded()) {
            usleep(5_000);
        }

        $outcome = (string) file_get_contents($this->folder.'/'.self::OUTCOME);
        array_map(unlink(...), glob($this->folder.'/*') ?: []);
        rmdir($this->folder);

        return $outcome;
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

    private function hasEnded(): bool
    {
        if (null !== $this->status) {
            return true;
        }

        $status = 0;

        if ($this->id === pcntl_waitpid($this->id, $status, WNOHANG)) {
            $this->status = $status;
        }

        return null !== $this->status;
    }
}
