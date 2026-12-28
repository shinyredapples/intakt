<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyFinding;

final readonly class ComposerPolicy
{
    private SettingChanges $settings;

    private RequirementChanges $requirements;

    private LockedPackageChanges $lockedPackages;

    private ComposerChangeDigest $digest;

    public function __construct(TrustedPackages $trusted, UpstreamTags $tags)
    {
        $this->settings = new SettingChanges();
        $this->requirements = new RequirementChanges($trusted);
        $this->lockedPackages = new LockedPackageChanges($trusted, $tags);
        $this->digest = new ComposerChangeDigest();
    }

    public function decide(DependencyFiles $old, DependencyFiles $new): DependencyDecision
    {
        try {
            $before = ComposerState::read($old);
            $after = ComposerState::read($new);
        } catch (ComposerFileUnreadable $unreadable) {
            // Named by the files as the head has them, because a file nobody can read has no entries to compare.
            return DependencyDecision::of([new DependencyFinding($unreadable->path, $unreadable->getMessage())], [], hash('sha256', serialize([$new->of(ComposerState::MANIFEST), $new->of(ComposerState::LOCK)])));
        }

        return DependencyDecision::of([
            ...$this->settings->between($before, $after),
            ...$this->requirements->between($before, $after),
            ...$this->lockedPackages->between($before, $after),
        ], $after->packagesAddedSince($before), $this->digest->of($before, $after));
    }
}
