<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\DecideDependencyChange;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyPath;
use Intakt\Plugin\Language\Contract\Language;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

final readonly class DecideDependencyChange
{
    // For all merge bases together, because a crafted history can have many and the watcher's pass waits for the answer.
    private const string TIME = '+60 seconds';

    public function __construct(
        private ChangedPaths $changed,
        private RevisionFiles $files,
        private Language $language,
        private ClockInterface $clock = new NativeClock(),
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
            $main = $this->changed->mainOf($repository);

            // Because in a SHA-256 mirror a 40-character name is an abbreviation that git would expand to whichever object it fits.
            if (strlen($head) !== strlen($main)) {
                throw CommitNameRefused::notFull($head);
            }

            $this->changed->mustBeCommit($repository, $head);
            $this->changed->mustBeComplete($repository);
            $decisions = $this->sinceEachMergeBase($repository, $main, $head);
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return DependencyDecision::unreadable('the change', $unreadable->getMessage());
        }

        // Never routine, because without a base there is nothing the change was judged against.
        if ([] === $decisions) {
            return DependencyDecision::unreadable('the change', 'git named no merge base');
        }

        return DependencyDecision::combined(...$decisions);
    }

    /**
     * @return list<DependencyDecision>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function sinceEachMergeBase(string $repository, string $main, string $head): array
    {
        $paths = array_map(static fn (DependencyPath $path): string => $path->value, $this->language->dependencyFiles());
        $new = $this->files->at($repository, $head, $paths);
        $decisions = [];
        $until = $this->clock->now()->modify(self::TIME);

        // From the merge base, never from main's tip, so a branch behind main is asked only about what it adds, not about what main added since.
        foreach ($this->changed->mergeBases($repository, $main, $head) as $base) {
            if ($this->clock->now() >= $until) {
                throw ChangeNotRead::because('its comparisons with main took too long');
            }

            $decision = $this->language->decideDependencies($this->files->at($repository, $base, $paths), $new);
            $decisions[] = $decision;

            // No further base, because one unread comparison leaves the whole change unread.
            if (null === $decision->identity) {
                break;
            }
        }

        return $decisions;
    }
}
