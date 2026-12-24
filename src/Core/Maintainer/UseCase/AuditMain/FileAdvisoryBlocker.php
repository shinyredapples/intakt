<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Maintainer\Domain\AdvisoryBlockerText;
use Intakt\Core\Maintainer\Domain\AdvisoryFinding;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockInterface;

// Files only what Intakt's own audit recorded about the commit main stands on now, and only tells the owner, starting nothing itself, so it is the same in an install that only reviews and at the limit of open pull requests.
final readonly class FileAdvisoryBlocker
{
    public function __construct(
        private MainAuditRecords $audits,
        private FiledAdvisoryBlockers $filed,
        private AdvisoryBlockers $blockers,
        private AdvisoryAlertsOfMain $alerts,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws MainAuditNotRecorded
     * @throws ExceptionInterface
     */
    public function fileFor(FailingAudit $failing, LockInterface $lock): void
    {
        $finding = $this->audits->findingOn($failing);

        if (!$finding instanceof AdvisoryFinding || $this->filed->cover($finding)) {
            return;
        }

        // Renewed before the forge is asked, because a tick that lost the lock would search and file beside the one that took it.
        $lock->refresh();
        $issue = $this->blockers->fileOnce($finding->project, AdvisoryBlockerText::of($finding), $this->filed->issueOf($finding));
        $this->filed->record($finding, $issue);
        $this->logger->info('Issue #{issue} of {project} is the blocker for the advisories Intakt found on {main}.', ['issue' => $issue, 'project' => $finding->project, 'main' => $finding->main->hash]);
        $this->alerts->raise($finding->project, $issue, $lock);
    }
}
