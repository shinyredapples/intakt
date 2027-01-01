<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ReadDecisionHead;

use Intakt\Core\Git\Contract\CleanMainMerges;
use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Contract\ProtectedDiff;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ComparedHead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Intakt\Core\Git\Domain\ProtectedPathRefused;
use Intakt\Core\Git\Domain\ProtectedPaths;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DecideDependencyChange;
use Intakt\Core\Git\UseCase\ListProtectedChanges\CommitNameRefused;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface;

final readonly class DecisionHeadsOfMirrors implements DecisionHeads
{
    /**
     * @param array<string, list<string>>                $protectedPaths
     * @param array<string, array<string, list<string>>> $approvalFloors
     */
    public function __construct(
        private ListProtectedChanges $changes,
        private DecideDependencyChange $dependencies,
        private Mirrors $mirrors,
        #[Autowire(param: GitServices::PROTECTED_PATHS)]
        private array $protectedPaths,
        #[Autowire(param: GitServices::APPROVAL_FLOORS)]
        private array $approvalFloors,
        private CleanMainMerges $merges = new CleanMainMerges(),
    ) {
    }

    #[NoDiscard]
    public function of(string $project, string $head, string $newestMainInHead): ?HeadDecisionContent
    {
        try {
            $compared = $this->changes->againstMain($this->mirrors->pathOf($project), $head, $newestMainInHead);
            if (!$compared instanceof ComparedHead) {
                return null;
            }

            $protected = $this->changes->diffOf($compared, new ProtectedPaths($this->protectedPaths[$project] ?? []), new ApprovalFloors($this->approvalFloors[$project] ?? []));
            if (!$protected instanceof ProtectedDiff) {
                return null;
            }

            $dependencies = $this->dependencies->against($compared);
            $cleanMergeOf = $this->merges->mergedHeadInMirror($compared->repository, $compared->head, $compared->main);
        } catch (ProjectNameRefused|CommitNameRefused|ProtectedPathRefused|RepositoryAttributesRefused|ExceptionInterface) {
            return null;
        }

        return null === $dependencies->identity ? null : new HeadDecisionContent($protected, $dependencies, $cleanMergeOf);
    }
}
