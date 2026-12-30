<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// One builder for every synthetic status line of proc_pid_stat(5), because the scan reads group (5), session (6), threads (20) and start time (22) by position, tells a process outside the group apart by the start time, and the tests must not drift apart. It uses no other class, because deploy-command.php loads it without the autoloader.
final readonly class ProcessStatLine
{
    public function __construct(
        private int $pid,
        private string $command,
        private string $state,
        private int $group,
        private int $session,
        private int $threads,
        private int $start,
    ) {
    }

    // One field follows the start time, because a line of Linux goes on after it.
    public function line(): string
    {
        return $this->upToTheThreads()." 0 {$this->start} 0\n";
    }

    // As a status that cannot tell the process apart from a later one with its pid.
    public function lineWithoutAStartTime(): string
    {
        return $this->upToTheThreads()."\n";
    }

    private function upToTheThreads(): string
    {
        return sprintf('%d (%s) %s 1 %d %d 0 -1 0 0 0 0 0 0 0 0 0 20 0 %d', $this->pid, $this->command, $this->state, $this->group, $this->session, $this->threads);
    }
}
