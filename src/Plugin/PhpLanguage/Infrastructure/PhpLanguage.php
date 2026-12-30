<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Infrastructure;

use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use Intakt\Plugin\Language\Contract\DependencyPath;
use Intakt\Plugin\Language\Contract\Language;
use Intakt\Plugin\PhpLanguage\Contract\PhpLanguageServices;
use Intakt\Plugin\PhpLanguage\Domain\ComposerPolicy;
use Intakt\Plugin\PhpLanguage\Domain\ComposerState;
use Intakt\Plugin\PhpLanguage\Domain\TrustedPackages;
use Intakt\Plugin\PhpLanguage\Domain\UpstreamTags;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PhpLanguage implements Language
{
    private ComposerPolicy $policy;

    /**
     * @param list<string> $trustedVendors
     * @param list<string> $packageTypes
     */
    public function __construct(
        UpstreamTags $tags,
        #[Autowire(param: PhpLanguageServices::TRUSTED_VENDORS)]
        array $trustedVendors,
        #[Autowire(param: PhpLanguageServices::PACKAGE_TYPES)]
        array $packageTypes,
        // Monotonic, so a wall clock set back or forward meanwhile never moves the limit of the lookups.
        #[Autowire(service: MonotonicClock::class)]
        ClockInterface $clock = new MonotonicClock(),
    ) {
        $this->policy = new ComposerPolicy(new TrustedPackages($trustedVendors, $packageTypes), $tags, $clock);
    }

    public function dependencyFiles(): array
    {
        return [new DependencyPath(ComposerState::MANIFEST), new DependencyPath(ComposerState::LOCK)];
    }

    #[NoDiscard]
    public function decideDependencies(iterable $bases, DependencyFiles $new): DependencyDecision
    {
        return $this->policy->decide($bases, $new);
    }
}
