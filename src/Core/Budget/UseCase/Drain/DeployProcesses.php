<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// Every process of one deploy carries a mark of its own in its environment, because a process that starts its own session or outlives its parent leaves the command's process group but keeps the environment it inherited.
final readonly class DeployProcesses
{
    private const string MARK = 'INTAKT_DEPLOY';
    // A bound on the sweeps, because a process may start another between a sweep's look and its kill.
    private const int SWEEPS = 20;

    private string $mark;
    private Process $process;

    /**
     * @param non-empty-list<string> $program
     */
    public function __construct(array $program, int $seconds)
    {
        $this->mark = bin2hex(random_bytes(16));
        $this->process = new Process(['setsid', '--wait', ...$program], null, [self::MARK => $this->mark])->setTimeout($seconds);
    }

    // Nothing the command started outlives the run, also when it ends in time, because the deploy's drain and lock end right after it.
    /**
     * @param Closure(string, string): void $output
     *
     * @throws ProcessTimedOutException
     */
    public function run(Closure $output): int
    {
        $this->process->start($output);
        $group = $this->process->getPid();

        try {
            return $this->process->wait();
        } finally {
            $this->stopEveryProcess($group);
        }
    }

    private function stopEveryProcess(?int $group): void
    {
        if (null !== $group) {
            posix_kill(-$group, SIGKILL);
        }

        for ($sweep = 0; $sweep < self::SWEEPS; ++$sweep) {
            $marked = $this->markedProcesses();
            if ([] === $marked) {
                return;
            }

            foreach ($marked as $pid) {
                posix_kill($pid, SIGKILL);
            }
        }
    }

    /**
     * @return list<int>
     */
    private function markedProcesses(): array
    {
        $marked = [];
        $environs = glob('/proc/[0-9]*/environ');
        foreach (false === $environs ? [] : $environs as $environ) {
            if (in_array(self::MARK.'='.$this->mark, explode("\0", $this->read($environ)), true)) {
                $marked[] = (int) basename(dirname($environ));
            }
        }

        return $marked;
    }

    // Empty for a process of another user or one that ended between the listing and the read, because neither can be one of this deploy's.
    private function read(string $environ): string
    {
        try {
            return new Filesystem()->readFile($environ);
        } catch (IOException) {
            return '';
        }
    }
}
