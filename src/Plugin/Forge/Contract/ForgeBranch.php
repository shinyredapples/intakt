<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ForgeBranch
{
    // Named by these, because neither forge marks a release branch otherwise and cleanup must never pick one.
    private const string RELEASE_NAME = '/^releases?(\z|[\/-])/';

    public function __construct(
        public string $name,
        public CommitId $head,
        public bool $isDefault,
        public bool $isProtected,
        public bool $isSymbolic,
    ) {
    }

    // The default branch on the forge the project lives on, pinned to the commit that forge lists; null rather than a failure, because a project on no forge, or a forge that names no default branch, has no main.
    /**
     * @param iterable<ProjectForgeBranches> $forges
     *
     * @throws ForgeReadFailed
     */
    public static function mainOf(string $project, iterable $forges): ?self
    {
        foreach ($forges as $forge) {
            $branches = $forge->of($project);

            if ($branches instanceof ForgeBranches) {
                return array_find($branches->branches(), static fn (self $branch): bool => $branch->isDefault);
            }
        }

        return null;
    }

    public static function isReleaseName(string $name): bool
    {
        return 1 === preg_match(self::RELEASE_NAME, $name);
    }

    public function isRelease(): bool
    {
        return self::isReleaseName($this->name);
    }

    // A symbolic branch is never deletable, because deleting through it would delete the branch it names.
    public function isDeletable(): bool
    {
        return !$this->isDefault && !$this->isProtected && !$this->isSymbolic && !$this->isRelease();
    }
}
