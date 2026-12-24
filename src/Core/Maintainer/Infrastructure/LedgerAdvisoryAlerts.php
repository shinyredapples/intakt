<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Psr\Log\LoggerInterface;

// The filed line is the raised alert, because a second record of it could be lost between the two and leave an issue nobody is told about.
final readonly class LedgerAdvisoryAlerts implements AdvisoryAlerts
{
    public function __construct(
        private Ledger $ledger,
        private ConfiguredRepositories $repositories,
        private LoggerInterface $logger,
    ) {
    }

    // An issue found again keeps its first moment, because it has waited for a repair since then.
    /**
     * @return list<AdvisoryAlert>
     */
    public function standingOldestFirst(): array
    {
        $standing = [];

        foreach ($this->ledger->readOfKinds(LedgerEventKind::AdvisoryBlockerFiled, LedgerEventKind::AdvisoryBlockerClosed) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $key = json_encode([$fields->text('project'), $fields->number('issue')], JSON_THROW_ON_ERROR);

            if (LedgerEventKind::AdvisoryBlockerClosed === $recorded->event->kind) {
                unset($standing[$key]);

                continue;
            }

            $alert = $standing[$key] ?? $this->alertIn($recorded, $fields);

            if ($alert instanceof AdvisoryAlert) {
                $standing[$key] = $alert;
            }
        }

        return array_values($standing);
    }

    // False when the ledger refuses the line, so the next look ends the alert again.
    public function end(AdvisoryAlert $alert): bool
    {
        $payload = json_encode(['project' => $alert->project, 'issue' => $alert->issue], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::AdvisoryBlockerClosed, $payload));

        if (!$appended->succeeded()) {
            $this->logger->error('Could not record that the alert of advisory blocker #{issue} of {project} ended, so the next look tries it again.', ['issue' => $alert->issue, 'project' => $alert->project, 'reason' => $appended->failure]);
        }

        return $appended->succeeded();
    }

    // No alert for a project that is watched no more, because no look at its main would ever end it.
    private function alertIn(RecordedEvent $filed, PayloadFields $fields): ?AdvisoryAlert
    {
        [$project, $issue] = [$fields->text('project'), $fields->number('issue')];
        $repository = null === $project ? null : $this->repositories->nameOf($project);

        if (!isset($project, $issue, $repository)) {
            return null;
        }

        return new AdvisoryAlert($project, $issue, sprintf('https://github.com/%s/issues/%d', $repository, $issue), $filed->recordedAt);
    }
}
