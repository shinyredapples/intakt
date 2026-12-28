<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One thing the owner decides, named by its content and not by its head, because a later head that keeps it asks nothing.
#[Exclude]
final readonly class ShownDecision
{
    public string $identity;

    /**
     * @param list<DependencyFinding> $findings
     */
    private function __construct(
        public OutcomeCause $cause,
        string $digest,
        public Paths $paths,
        public array $findings,
    ) {
        $this->identity = $cause->value.':'.$digest;
    }

    /**
     * @return list<self>
     */
    public static function shownBy(HeadDecisionContent $content): array
    {
        $decisions = [];
        if (!$content->protected->paths->isEmpty()) {
            $decisions[] = new self(OutcomeCause::ProtectedPaths, $content->protected->digest, $content->protected->paths, []);
        }

        if ($content->dependencies->needsOwner() && null !== $content->dependencies->identity) {
            $decisions[] = new self(OutcomeCause::DependencyChange, $content->dependencies->identity, new Paths(), $content->dependencies->findings);
        }

        return $decisions;
    }
}
