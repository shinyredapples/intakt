<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\CiExcerpt;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;

// Inside the forge boundary, so no log text leaves it before the scan cleared its run and each line was redacted.
final readonly class GitHubCiExcerpt
{
    public function __construct(
        private CiRunProvenance $provenance,
        private GitHubJobLogs $logs,
        private CiLogExcerpt $excerpts,
        private Redactor $redactor,
    ) {
    }

    public function of(FailedRunJob $failed): ?CiExcerpt
    {
        // Before any log request, because a job of an unscanned workflow may print what the runner can reach.
        if (!$this->provenance->provesTheScanCovers($failed)) {
            return null;
        }

        $excerpt = $this->selected($failed);

        return $excerpt instanceof FailedStepExcerpt ? $this->redacted($excerpt) : null;
    }

    // The excerpt only adds to the count, so a log that cannot be read leaves the count to go back alone.
    private function selected(FailedRunJob $failed): ?FailedStepExcerpt
    {
        $id = $failed->job['id'] ?? null;

        try {
            return $this->excerpts->of($failed->job, $this->logs->linesOf($failed->repository, is_int($id) ? $id : 0));
        } catch (ForgeReadFailed|ForgeRateLimited) {
            return null;
        }
    }

    // Line by line, because a line the redaction cannot read then becomes one marker instead of hiding the whole excerpt.
    private function redacted(FailedStepExcerpt $excerpt): CiExcerpt
    {
        return new CiExcerpt($this->redactor->redact($excerpt->step), implode("\n", array_map($this->redactor->redact(...), $excerpt->lines)));
    }
}
