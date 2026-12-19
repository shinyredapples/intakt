<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

interface ParkedQuestions
{
    // Null without a stored row, and for a row outside the shape the parking writes, because a reader must never show a question it cannot vouch for.
    public function of(string $project, int $task): ?ParkedQuestion;

    // Read from Intakt's own record of each parked task, never from a label, because a label is only its mirror and an account with write access can set one.
    /**
     * @return list<ParkedTask>
     */
    public function tasksOf(string $project): array;

    // One read for every parked task of the project, so a reader that only asks which pull request heads wait on the owner does not read a question per task. A row outside the shape the parking writes names no head.
    /**
     * @return list<PullRequestHead>
     */
    public function headsOf(string $project): array;
}
