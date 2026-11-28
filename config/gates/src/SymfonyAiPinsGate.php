<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;

final readonly class SymfonyAiPinsGate implements Gate
{
    private const string PACKAGE_PREFIX = 'symfony/ai-';

    private const array SECTIONS = ['require', 'require-dev'];

    // Because Composer reads 1.2 or 1.2.* as ranges too, a pin names all three parts, optionally followed by one pre-release stability such as -BETA1.
    private const string EXACT_VERSION = '/\A\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)(?:\.?\d+)?)?\z/i';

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
            $findings = [...$findings, ...$this->findingsIn($section, $manifest[$section] ?? [])];
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    /**
     * @return array<mixed>|string
     */
    private function manifestOf(Workspace $workspace): array|string
    {
        $file = $workspace->root.'/composer.json';
        $json = is_file($file) && is_readable($file) ? file_get_contents($file) : false;

        if (false === $json) {
            return 'composer.json not found or not readable, so the Symfony AI pins cannot be read';
        }

        try {
            $manifest = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return 'composer.json is not valid JSON: '.$exception->getMessage();
        }

        return is_array($manifest) ? $manifest : 'composer.json holds no JSON object, so the Symfony AI pins cannot be read';
    }

    /**
     * @return list<string>
     */
    private function findingsIn(string $section, mixed $requirements): array
    {
        if (!is_array($requirements)) {
            return ['composer.json: "'.$section.'" is not an object, so its Symfony AI pins cannot be read'];
        }

        $findings = [];

        foreach ($requirements as $package => $constraint) {
            if (!str_starts_with(strtolower((string) $package), self::PACKAGE_PREFIX)) {
                continue;
            }

            if (!is_string($constraint) || 1 !== preg_match(self::EXACT_VERSION, $constraint)) {
                $findings[] = sprintf('composer.json: %s "%s" is %s, not an exact version; %s', $section, $package, json_encode($constraint, JSON_UNESCAPED_SLASHES), self::HOW_TO_COMPLY);
            }
        }

        return $findings;
    }
}
