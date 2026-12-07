<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Contract\OpenPullRequestCounts;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(OpenPullRequestCounts::class)]
final readonly class LedgerOpenPullRequestCounts implements OpenPullRequestCounts
{
    /**
     * @param array<int|string, ?int> $limits
     */
    public function __construct(
        private Ledger $ledger,
        private BuildSlots $slots,
        private LoggerInterface $logger,
        #[Autowire(param: LanesServices::HEADS_IN_FLIGHT)]
        private array $limits,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
    ) {
    }

    public function of(string $project): OpenPullRequests
    {
        $limit = $this->limitOf($project)->heads;
        $first = $this->openOf($project);
        if (null === $first) {
            return new OpenPullRequests($limit);
        }

        // The marks are read between two counts and the newer one is shown, so a recount at the limit keeps the notice and no mark is paired with a count older than itself.
        $builds = $this->slots->startedOnExpiringRoomFor($project);
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadsInFlightCounted, $project);
        $open = $newest instanceof RecordedEvent ? PayloadFields::of($newest)->number('open') : null;
        if (!$newest instanceof RecordedEvent || null === $open) {
            return new OpenPullRequests($limit);
        }

        return new OpenPullRequests($limit, $open, $newest->recordedAt, $builds);
    }

    // The build slots where the project sets no limit, because every slot may build for one project and a limit below them would leave builders idle.
    public function limitOf(string $project): HeadsInFlightLimit
    {
        return new HeadsInFlightLimit($this->limits[$project] ?? $this->slotCount);
    }

    // A refused append is logged and answered false, because the count still decides this fill's hold, while a lift of the limit needs the count it was lifted from on record.
    public function record(string $project, OpenPullRequests $counted): bool
    {
        $payload = json_encode(['project' => $project, 'open' => $counted->open, 'limit' => $counted->limit, 'held' => $counted->holdsNewTasks()], JSON_THROW_ON_ERROR);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, $payload, $project));
        if (!$appended->succeeded()) {
            $this->logger->warning('The count of open pull requests of project {project} was not recorded: {reason}', ['project' => $project, 'reason' => $appended->failure]);
        }

        return $appended->succeeded();
    }

    private function openOf(string $project): ?int
    {
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadsInFlightCounted, $project);

        return $newest instanceof RecordedEvent ? PayloadFields::of($newest)->number('open') : null;
    }
}
