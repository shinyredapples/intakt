<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\DecideDependencyChange;

use DateTimeImmutable;
use Generator;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ComparedHead;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Intakt\Plugin\Language\Contract\DependencyPath;
use Intakt\Plugin\Language\Contract\Language;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DecideDependencyChange
{
    // For all merge bases together, because a crafted history can have many and the watcher's pass waits for the answer.
    private const string TIME = '+60 seconds';

    public function __construct(
        private ChangedPaths $changed,
        private RevisionFiles $files,
        private Language $language,
        // Monotonic, so a wall clock set back or forward meanwhile never moves the limit.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock = new MonotonicClock(),
    ) {
    }

    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function of(string $repository, string $head): DependencyDecision
    {
        $this->changed->mustBeFullCommitName($head);

        try {
            $repository = $this->changed->repositoryAt($repository);
            $compared = new ComparedHead($repository, $this->changed->mainOf($repository), $head);
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return DependencyDecision::unreadable('the change', $unreadable->getMessage());
        }

        return $this->against($compared);
    }

    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function against(ComparedHead $compared): DependencyDecision
    {
        // Because in a SHA-256 mirror a 40-character name is an abbreviation that git would expand to whichever object it fits.
        if (strlen($compared->head) !== strlen($compared->main)) {
            throw CommitNameRefused::notFull($compared->head);
        }

        $until = $this->clock->now()->modify(self::TIME);

        try {
            $this->changed->mustBeCommit($compared->repository, $compared->head);
            $this->changed->mustBeComplete($compared->repository);

            return $this->language->decideDependencies($this->filesAtEachMergeBase($compared, $until), $this->files->at($compared->repository, $compared->head, $this->paths()));
        } catch (DependencyFileNotRegular $irregular) {
            return $this->namedByItsCommits($compared, $until, $irregular);
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return DependencyDecision::unreadable('the change', $unreadable->getMessage());
        }
    }

    // From the merge base, never from main's tip, so a branch behind main is asked only about what it adds, not about what main added since.
    /**
     * @return Generator<int, DependencyFiles>
     *
     * @throws ChangeNotRead
     * @throws DependencyFileNotRegular
     * @throws RepositoryAttributesRefused
     */
    private function filesAtEachMergeBase(ComparedHead $compared, DateTimeImmutable $until): Generator
    {
        foreach ($this->mergeBasesUntil($compared, $until) as $base) {
            yield $this->files->at($compared->repository, $base, $this->paths());
        }
    }

    /**
     * @return Generator<int, string>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function mergeBasesUntil(ComparedHead $compared, DateTimeImmutable $until): Generator
    {
        foreach ($this->changed->mergeBases($compared->repository, $compared->main, $compared->head) as $base) {
            if ($this->clock->now() >= $until) {
                throw ChangeNotRead::because('its comparisons with main took too long');
            }

            yield $base;
        }
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_map(static fn (DependencyPath $path): string => $path->value, $this->language->dependencyFiles());
    }

    // A decision and not a failed read, because the commit holds the link on every later read too. Named by the whole commits, because a link can lead to any file, which changes what Composer installs while the link stays the same.
    private function namedByItsCommits(ComparedHead $compared, DateTimeImmutable $until, DependencyFileNotRegular $irregular): DependencyDecision
    {
        try {
            $bases = iterator_to_array($this->mergeBasesUntil($compared, $until), preserve_keys: false);
        } catch (ChangeNotRead|RepositoryAttributesRefused) {
            return DependencyDecision::unreadable('the change', $irregular->getMessage());
        }

        // In one order, because git promises none for the merge bases.
        sort($bases, SORT_STRING);

        return DependencyDecision::of([new DependencyFinding('the change', $irregular->getMessage())], [], hash('sha256', serialize([$bases, $compared->head])));
    }
}
