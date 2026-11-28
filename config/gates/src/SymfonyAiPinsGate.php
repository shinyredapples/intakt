<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use JsonException;
use stdClass;
use UnexpectedValueException;

final readonly class SymfonyAiPinsGate implements Gate
{
    private const string PACKAGE_PREFIX = 'symfony/ai-';

    private const array SECTIONS = ['require', 'require-dev'];

    // Because an inline alias makes Composer report the release as another version.
    private const string INLINE_ALIAS = '/\sas\s/i';

    private const string HOW_TO_COMPLY = 'require one release, such as "1.2.3" or "1.0.0-BETA1" (rule: Symfony AI packages are pinned at exact versions)';

    public function name(): string
    {
        return 'ai-pins';
    }

    public function run(Workspace $workspace): GateResult
    {
        $manifest = $this->manifestOf($workspace);

        if (is_string($manifest)) {
            return GateResult::failedBecause($this->name(), $manifest);
        }

        $findings = [];

        foreach (self::SECTIONS as $section) {
            if (property_exists($manifest, $section)) {
                $findings = [...$findings, ...$this->findingsIn($section, $manifest->{$section})];
            }
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    private function manifestOf(Workspace $workspace): stdClass|string
    {
        $file = $workspace->root.'/composer.json';
        $json = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

        if (false === $json) {
            return 'composer.json not found or not readable, so the Symfony AI pins cannot be read';
        }

        try {
            // Objects stay objects, because a JSON list in their place is no manifest Composer reads.
            $manifest = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return 'composer.json is not valid JSON: '.$exception->getMessage();
        }

        return $manifest instanceof stdClass ? $manifest : 'composer.json holds no JSON object, so the Symfony AI pins cannot be read';
    }

    /**
     * @return list<string>
     */
    private function findingsIn(string $section, mixed $requirements): array
    {
        if (!$requirements instanceof stdClass) {
            return ['composer.json: "'.$section.'" is not an object, so its Symfony AI pins cannot be read'];
        }

        $findings = [];

        foreach (get_object_vars($requirements) as $package => $constraint) {
            if (str_starts_with(strtolower((string) $package), self::PACKAGE_PREFIX) && !$this->pinsOneRelease($constraint)) {
                $findings[] = sprintf('composer.json: %s "%s" is %s, not an exact version; %s', $section, $package, json_encode($constraint, JSON_UNESCAPED_SLASHES), self::HOW_TO_COMPLY);
            }
        }

        return $findings;
    }

    // Because Composer reads 1.2, v1.2.0 and =1.2.0 as the same single release, its own parser says whether a constraint pins one.
    private function pinsOneRelease(mixed $constraint): bool
    {
        if (!is_string($constraint) || 1 === preg_match(self::INLINE_ALIAS, $constraint)) {
            return false;
        }

        try {
            $parsed = new VersionParser()->parseConstraints($constraint);
        } catch (UnexpectedValueException) {
            return false;
        }

        if (!$parsed instanceof Constraint || '==' !== $parsed->getOperator()) {
            return false;
        }

        $version = $parsed->getVersion();

        // Because a branch moves, dev-main and 1.0.x-dev are no release.
        return !str_starts_with($version, 'dev-') && !str_ends_with($version, '-dev');
    }
}
