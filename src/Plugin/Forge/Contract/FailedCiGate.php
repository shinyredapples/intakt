<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// Carries the commit and the origin with the gate's name, because a gate failing on one head or one pull request must not be read as failing on another (docs/design/05-architecture/08-merge.md#blockers).
final readonly class FailedCiGate
{
    // The dependency audit as the check's summary names it, because the forge reports gates by that name.
    public const string AUDIT = 'audit';

    // `failedAt` is the second the gate step completed, because a pass that started before it says nothing about what made it fail. `base` is null on a branch's own run, which tests the head alone.
    public function __construct(
        public string $gate,
        public CommitId $head,
        public CiRunOrigin $origin,
        public DateTimeImmutable $failedAt,
        public ?TestedBase $base = null,
    ) {
    }

    // The head and the origin are checked again, because the forge's answer is untrusted and only the branch's own runs at its pinned head are the branch's evidence; the latest failure is the answer, so what is compared with it must follow every one of them.
    /**
     * @param list<self> $failures
     */
    public static function latestOn(ForgeBranch $branch, string $gate, array $failures): ?DateTimeImmutable
    {
        $own = array_filter($failures, static fn (self $failed): bool => $gate === $failed->gate && $failed->head->equals($branch->head) && !CiRunOrigin::isPullRequestEvent($failed->origin->event));

        return [] === $own ? null : max(array_map(static fn (self $failed): DateTimeImmutable => $failed->failedAt, $own));
    }
}
