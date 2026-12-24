<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\AdvisoryAlertsChanged;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// Tells the owner and starts nothing, because at the limit of open pull requests, and in an install that only reviews, no build would take the issue (docs/design/05-architecture/08-merge.md#blockers).
final readonly class AdvisoryAlertsOfMain
{
    // Neither main's commit nor the failure, because every new one would push the same open issue again.
    private const string STATE = 'advisory_blocker';

    public function __construct(
        private LedgerAdvisoryAlerts $alerts,
        private AdvisoryBlockers $blockers,
        private Notices $notices,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @throws ExceptionInterface
     */
    public function bringUpToDate(string $project, LockInterface $lock): void
    {
        foreach ($this->alerts->standingOldestFirst() as $alert) {
            if ($alert->project === $project) {
                $this->look($alert, $lock);
            }
        }
    }

    /**
     * @throws ExceptionInterface
     */
    public function raise(string $project, int $issue, LockInterface $lock): void
    {
        // Before the renewal, because the ledger already holds the alert and a later look at the same failure raises nothing, so a lost lock must not keep it from an open page.
        $this->events->dispatch(new AdvisoryAlertsChanged());
        // Renewed before the alert is read, because filing can outlast the lock and the tick that took it may have ended the alert.
        $lock->refresh();
        $alert = array_find($this->alerts->standingOldestFirst(), static fn (AdvisoryAlert $standing): bool => $standing->isAbout($project, $issue));

        if ($alert instanceof AdvisoryAlert) {
            $this->push($alert);
        }
    }

    // A failed read is logged here, because it must neither end the alert nor keep the look from filing what it finds.
    /**
     * @throws ExceptionInterface
     */
    private function look(AdvisoryAlert $alert, LockInterface $lock): void
    {
        try {
            $closed = $this->blockers->isClosed($alert->project, $alert->issue);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('The blocker issue #{issue} of {project} could not be read, so its alert stays until a later look.', ['issue' => $alert->issue, 'project' => $alert->project, 'exception' => $failure]);

            return;
        }

        // Renewed after the read, because a tick that took a lost lock may have ended the alert, or found the issue open again.
        $lock->refresh();

        if ($closed) {
            $this->end($alert);

            return;
        }

        // Again for an issue still open, because a tick that died after it recorded the filing pushed nothing; Notices pushes each issue once.
        $this->push($alert);
    }

    // Announced at each end and not once after the look, because a lock lost at a later alert stops the look.
    private function end(AdvisoryAlert $alert): void
    {
        if ($this->alerts->end($alert)) {
            $this->events->dispatch(new AdvisoryAlertsChanged());
        }
    }

    private function push(AdvisoryAlert $alert): void
    {
        $message = sprintf('Main of %s has security advisories, and no build starts by itself. Blocker #%d waits for a repair: %s', $alert->project, $alert->issue, $alert->address);
        $this->notices->send(new Notice(NoticeKind::Owner, $alert->project, '#'.$alert->issue, self::STATE, $message));
    }
}
