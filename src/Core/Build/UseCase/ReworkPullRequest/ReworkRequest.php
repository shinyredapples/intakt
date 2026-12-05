<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

final readonly class ReworkRequest
{
    public function __construct(
        public string $project,
        public int $number,
    ) {
    }

    // The subject of a not_open refusal only, because no pull request was listed to name it by; length-prefixed before hashing, so no project name can end where another begins, and hashed, so a long project name still fits the ledger's subject column.
    public function key(): string
    {
        return 'rework-'.hash('sha256', sprintf('%d:%s:%d', strlen($this->project), $this->project, $this->number));
    }
}
