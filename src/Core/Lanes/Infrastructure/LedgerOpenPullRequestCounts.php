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
    private const string STARTED_ON_EXPIRING_ROOM = 'started_on_expiring_room';

    /**
     * @param array<int|string, ?int> $limits
     */
    public function __construct(
        private Ledger $ledger,
        private LoggerInterface $logger,
        #[Autowire(param: LanesServices::HEADS_IN_FLIGHT)]
        private array $limits,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slots,
    ) {
    }

    public function of(string $project): OpenPullRequests
    {
        $limit = $this->limitOf($project)->heads;
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadsInFlightCounted, $project);
        if (!$newest instanceof RecordedEvent) {
            return new OpenPullRequests($limit);
        }

        $fields = PayloadFields::of($newest);
        $open = $fields->number('open');
        if (null === $open) {
            return new OpenPullRequests($limit);
        }

        $counted = new OpenPullRequests($limit, $open, $newest->recordedAt);

        return $fields->has(self::STARTED_ON_EXPIRING_ROOM) ? $counted->withANewTaskStartedOnExpiringRoom() : $counted;
    }

    // The build slots where the project sets no limit, because every slot may build for one project and a limit below them would leave builders idle.
    public function limitOf(string $project): HeadsInFlightLimit
    {
        return new HeadsInFlightLimit($this->limits[$project] ?? $this->slots);
    }

    // A refused append is only logged, because the count still decides this fill; only the project page misses it.
    public function record(string $project, OpenPullRequests $counted): void
    {
        $fields = ['project' => $project, 'open' => $counted->open, 'limit' => $counted->limit, 'held' => $counted->holdsNewTasks()];
        $payload = json_encode($counted->startedOnExpiringRoom ? [...$fields, self::STARTED_ON_EXPIRING_ROOM => true] : $fields, JSON_THROW_ON_ERROR);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, $payload, $project));
        if (!$appended->succeeded()) {
            $this->logger->warning('The count of open pull requests of project {project} was not recorded: {reason}', ['project' => $project, 'reason' => $appended->failure]);
        }
    }
}
