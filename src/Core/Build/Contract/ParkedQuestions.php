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

    // Only the head a rework run was sent to fix and asked about instead, and only while that run's question is the stored one, because an answer clears or replaces the row and the head must then move on (docs/architecture/dashboard.md).
    /**
     * @return list<QuestionedHead>
     */
    public function headsHeldUpOn(string $project, string $change): array;
}
