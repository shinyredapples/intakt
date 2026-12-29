<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Maintainer\Contract\MainAudits;
use Intakt\Core\Maintainer\Domain\AuditState;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Core\Maintainer\Domain\MainAudit;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

// CI, on main or on the open heads, only says that the audit failed; which advisories hit main is read from Intakt's own audit of main's lock file, because a log is text the tested code can print (docs/design/05-architecture/08-merge.md#blockers).
final readonly class AuditMain implements MainAudits
{
    public function __construct(
        private MainLooks $looks,
        private AuditFailureOnMain $ci,
        private TrustedAudit $audit,
        private MainAuditRecords $records,
        private FileAdvisoryBlocker $blocker,
        private AdvisoryAlertsOfMain $alerts,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Held from the look to the filed issue, so two overlapping ticks of a project run one audit and file one issue.
    #[Override]
    public function auditWhereItsCiFails(string $project): void
    {
        $lock = $this->locks->createLock('main-audit-'.hash('sha256', $project));

        if (!$this->acquired($lock, $project)) {
            return;
        }

        try {
            if ($this->looks->isDue($project)) {
                $this->lookAt($project, $lock);
            }
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited|ChangeNotFound|MainAuditNotRecorded|ExceptionInterface $failure) {
            $this->leftToTheNextLook($project, $failure);
        } finally {
            $this->released($lock, $project);
        }
    }

    // Tried without waiting, because a tick has a time budget; a busy lock means another tick looks right now.
    private function acquired(LockInterface $lock, string $project): bool
    {
        try {
            return $lock->acquire(false);
        } catch (ExceptionInterface $failure) {
            $this->leftToTheNextLook($project, $failure);

            return false;
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     * @throws MainAuditNotRecorded
     * @throws ExceptionInterface
     */
    private function lookAt(string $project, LockInterface $lock): void
    {
        // Before main's CI is asked, because the merged fix that closes the issue also turns main green, and its alert must end then too.
        $this->alerts->bringUpToDate($project, $lock);
        $failing = $this->ci->of($project);

        if (!$failing instanceof FailingAudit) {
            return;
        }

        if (!$this->records->settle($failing)) {
            $this->audited($failing, $lock);
        }

        $this->blocker->fileFor($failing, $lock);
    }

    /**
     * @throws MainAuditNotRecorded
     * @throws ExceptionInterface
     */
    private function audited(FailingAudit $failing, LockInterface $lock): void
    {
        $audit = $this->audit->of($failing);
        // Renewed before the write, because the reads and the audit can outlast the lock's lifetime; a lock another tick took in the meantime leaves the record to that tick.
        $lock->refresh();
        $this->records->record($failing, $audit);
        $this->reported($failing, $audit);
    }

    private function reported(FailingAudit $failing, MainAudit $audit): void
    {
        $context = ['project' => $failing->project, 'main' => $failing->main->hash, 'state' => $audit->state->value];

        if (AuditState::Unknown === $audit->state) {
            $this->logger->warning('CI fails the audit on what main of {project} locks, but Intakt\'s audit of {main} could not run, so its state is unknown: {cause}', [...$context, 'cause' => $audit->cause?->value, 'detail' => $audit->detail]);

            return;
        }

        $this->logger->info('CI fails the audit on what main of {project} locks, and Intakt audited {main} itself: {state}.', $context);
    }

    private function leftToTheNextLook(string $project, Throwable $failure): void
    {
        $this->logger->warning('The audit of the main branch of {project}, or the blocker issue for it, is left to a later look, because the forge, the lock or the ledger failed.', ['project' => $project, 'exception' => $failure]);
    }

    // Logged instead of thrown, because the line is already written and a failed give-back must not stop the tick's heads; the lock's own lifetime frees it.
    private function released(LockInterface $lock, string $project): void
    {
        try {
            $lock->release();
        } catch (ExceptionInterface $failure) {
            $this->logger->warning('The lock of the audit of the main branch of {project} was not given back and frees itself when it expires.', ['project' => $project, 'exception' => $failure]);
        }
    }
}
