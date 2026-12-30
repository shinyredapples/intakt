<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

final readonly class ComposerPolicy
{
    private SettingChanges $settings;

    private RequirementChanges $requirements;

    private ComposerChangeDigest $digest;

    public function __construct(
        private TrustedPackages $trusted,
        private UpstreamTags $tags,
        private ClockInterface $clock = new MonotonicClock(),
    ) {
        $this->settings = new SettingChanges();
        $this->requirements = new RequirementChanges($trusted);
        $this->digest = new ComposerChangeDigest();
    }

    /**
     * @param iterable<DependencyFiles> $bases
     */
    public function decide(iterable $bases, DependencyFiles $new): DependencyDecision
    {
        $lookups = new TagLookups($this->tags, $this->clock);
        $decisions = [];
        foreach ($bases as $old) {
            $decision = $this->since($old, $new, $lookups);
            $decisions[] = $decision;

            // No further base, because one unread comparison leaves the whole change unread.
            if (null === $decision->identity) {
                break;
            }
        }

        return DependencyDecision::combined(...$decisions);
    }

    private function since(DependencyFiles $old, DependencyFiles $new, TagLookups $lookups): DependencyDecision
    {
        try {
            $before = ComposerState::read($old);
            $after = ComposerState::read($new);
        } catch (ComposerFileUnreadable $unreadable) {
            // Named by the whole files on both sides, because a file nobody can read has no entries to compare.
            return DependencyDecision::of([new DependencyFinding($unreadable->path, $unreadable->getMessage())], [], hash('sha256', serialize([$old->of(ComposerState::MANIFEST), $old->of(ComposerState::LOCK), $new->of(ComposerState::MANIFEST), $new->of(ComposerState::LOCK)])));
        }

        $findings = [
            ...$this->settings->between($before, $after),
            ...$this->requirements->between($before, $after),
            ...new LockedPackageChanges($this->trusted, $lookups)->between($before, $after),
        ];

        // Unnamed after a failed lookup, because that says nothing about the package, while a tag that was read and does not match is a decision.
        return DependencyDecision::of($findings, $after->packagesAddedSince($before), $lookups->areComplete() ? $this->digest->of($before, $after) : null);
    }
}
