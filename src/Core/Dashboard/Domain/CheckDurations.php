<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Intakt\Core\Review\Contract\ChangeAddress;

// The recent `check` durations of main and of each open pull request, as the status reads them, so the board's status line shows a check that creeps toward CI's limit before CI cancels it (#5282).
final readonly class CheckDurations
{
    // Keyed by any array key, because PHP turns a project named by digits into an integer key.
    /**
     * @param array<array-key, list<array{run: int, attempt: int, completed_at: string, seconds: int}>>                                      $main
     * @param array<array-key, list<array{change: string, checks: list<array{run: int, attempt: int, completed_at: string, seconds: int}>}>> $pullRequests
     */
    public function __construct(
        private array $main = [],
        private array $pullRequests = [],
    ) {
    }

    // By project name, main before its pull requests, which keep the read's order (the one whose check ended last first); each group's durations newest first, as read.
    /**
     * @return list<array{project: string, scope: string, durations: list<string>}>
     */
    public function groups(): array
    {
        $projects = array_unique([...array_map(strval(...), array_keys($this->main)), ...array_map(strval(...), array_keys($this->pullRequests))]);
        sort($projects, SORT_STRING);
        $groups = [];

        foreach ($projects as $project) {
            $groups = [...$groups, ...$this->mainGroupOf($project), ...$this->pullRequestGroupsOf($project)];
        }

        return $groups;
    }

    /**
     * @return list<array{project: string, scope: string, durations: list<string>}>
     */
    private function mainGroupOf(string $project): array
    {
        $checks = $this->main[$project] ?? [];

        return [] === $checks ? [] : [['project' => $project, 'scope' => 'main', 'durations' => $this->durationsOf($checks)]];
    }

    /**
     * @return list<array{project: string, scope: string, durations: list<string>}>
     */
    private function pullRequestGroupsOf(string $project): array
    {
        return array_map(fn (array $pull): array => [
            'project' => $project,
            'scope' => $this->scopeOf($pull['change']),
            'durations' => $this->durationsOf($pull['checks']),
        ], $this->pullRequests[$project] ?? []);
    }

    // The number alone for a GitHub pull request, because the project already names its repository and the line has little room; any other address as recorded, because it has no shorter name.
    private function scopeOf(string $change): string
    {
        $number = ChangeAddress::pullRequestNumber($change);

        return null === $number ? $change : '#'.$number;
    }

    /**
     * @param list<array{run: int, attempt: int, completed_at: string, seconds: int}> $checks
     *
     * @return list<string>
     */
    private function durationsOf(array $checks): array
    {
        return array_map(static fn (array $check): string => $check['seconds'] < 60 ? $check['seconds'].'s' : sprintf('%dm %02ds', intdiv($check['seconds'], 60), $check['seconds'] % 60), $checks);
    }
}
