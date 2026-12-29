<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpGate\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Plugin\Gate\Contract\CachedGate;
use Intakt\Plugin\Gate\Contract\CheckSteps;
use Intakt\Plugin\Gate\Contract\DependencyStep;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Intakt\Plugin\Gate\Contract\LockFiles;
use Intakt\Plugin\PhpGate\Contract\PhpGateSteps;

final readonly class PhpGate implements Gate
{
    // packagist.org too, because Composer asks it for the security advisories of the audit gate, and GitHub's archives, because Composer downloads release files from them after reading Packagist's metadata.
    private const array REGISTRIES = ['repo.packagist.org', 'packagist.org', 'api.github.com', 'codeload.github.com'];

    // The gates that keep results in the cache folder, each with the files that hold them: PHP CS Fixer's cache, PHPStan's result cache and Rector's entry per file, in one folder per batch.
    private const array RESULT_PATTERNS = [
        'cs' => '#\Aphp-cs-fixer-[^/]+\.cache\z#',
        'phpstan' => '#\Aphpstan-[^/]+/resultCache\.php\z#',
        'rector' => '#\Arector(?:-\d+)?/.+\.php\z#',
    ];

    // The manifest too, because its platform config and autoload rules change what an install from the same lock file holds.
    private const array LOCK_FILES = ['composer.json', 'composer.lock'];

    public function checkSteps(?string $configuredCommand): CheckSteps
    {
        if (null === $configuredCommand || '' === trim($configuredCommand)) {
            return new CheckSteps(PhpGateSteps::INSTALL, PhpGateSteps::CHECK);
        }

        return new CheckSteps($configuredCommand);
    }

    public function isTestFile(string $path): bool
    {
        // Under tests/ only, so a path never starts with a dash that phpunit would read as an option; PHPUnit's suffix alone counts too (tests/Test.php); the dot excludes a line break.
        return 1 === preg_match('#\Atests/.*Test\.php\z#D', $path);
    }

    public function testSteps(Paths $tests): CheckSteps
    {
        return new CheckSteps(...array_map(static fn (string $path): string => sprintf(PhpGateSteps::REGRESSION_TEST, escapeshellarg($path)), [...$tests]));
    }

    public function registryHosts(): EgressHosts
    {
        return new EgressHosts(...self::REGISTRIES);
    }

    public function dependencyStep(?string $configuredCommand): ?DependencyStep
    {
        if (null !== $configuredCommand && '' !== trim($configuredCommand)) {
            return null;
        }

        return new DependencyStep(new LockFiles(...self::LOCK_FILES), PhpGateSteps::PHP_VERSION_PROBE, PhpGateSteps::LOCKED_INSTALL, PhpGateSteps::GENERATE, PhpGateSteps::INSTALL);
    }

    public function gatesCacheStep(?string $configuredCommand): ?GatesCacheStep
    {
        if (null !== $configuredCommand && '' !== trim($configuredCommand)) {
            return null;
        }

        // The same two inputs as CI's cache key, because the analysers' versions and the gates' own code both change what a cached result means.
        return new GatesCacheStep(PhpGateSteps::GATES_CACHE_VARIABLE, 'composer.lock', 'config/gates', PhpGateSteps::CHECK, sprintf(PhpGateSteps::CHECK_ONLY, implode(',', array_keys(self::RESULT_PATTERNS))), $this->cachedGates());
    }

    /**
     * @return non-empty-list<CachedGate>
     */
    private function cachedGates(): array
    {
        return array_map(static fn (string $name, string $pattern): CachedGate => new CachedGate($name, $pattern), array_keys(self::RESULT_PATTERNS), array_values(self::RESULT_PATTERNS));
    }
}
