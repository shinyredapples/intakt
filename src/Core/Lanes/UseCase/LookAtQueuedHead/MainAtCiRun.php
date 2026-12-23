<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

// CI checks the head merged with main, so a red run on a head behind main can fail for what main got since, and only a run on a head that held main speaks about the head alone (#5862).
final readonly class MainAtCiRun
{
    /**
     * @param iterable<ProjectForgeBranches>                         $forges
     * @param array<string, array{repository: string, base: string}> $projects
     */
    public function __construct(
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    // True without a main, because there is then nothing the head could be behind.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function wasHeldBy(ReviewLaneHead $red, CiState $ci): bool
    {
        $main = ForgeBranch::mainOf($red->project, $this->forges);
        $startedAt = $ci->decidingSince();

        return !$main instanceof ForgeBranch || !$startedAt instanceof DateTimeImmutable
            || $this->answerTo(new HeldBaseWhen($this->cloneOf($red->project, $main), new ChangeId($red->change), $red->commitId(), $main->head, $startedAt));
    }

    // Against main and not the watched base, because main is what a rework of a red head merges.
    /**
     * @throws ForgeReadFailed
     */
    private function cloneOf(string $project, ForgeBranch $main): ChangeSource
    {
        $repository = $this->projects[$project]['repository'] ?? throw $this->unreadable(sprintf('project "%s" has no watched clone.', $project));

        return new ChangeSource($repository, $main->name);
    }

    private function unreadable(string $reason): ForgeReadFailed
    {
        return new ForgeReadFailed('Whether the red head held main when its CI ran could not be read: '.$reason);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function answerTo(HeldBaseWhen $question): bool
    {
        try {
            $held = $this->queries->dispatch($question)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $cause = array_first($failed->getWrappedExceptions()) ?? $failed;

            throw new ForgeReadFailed('Whether the red head held main when its CI ran could not be read: '.$cause->getMessage(), previous: $cause);
        }

        return is_bool($held) ? $held : throw $this->unreadable('the clone gave no answer.');
    }
}
