<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

// Because a when@<env> key holds the configuration of one environment, its sections count like the others.
final readonly class YamlSections
{
    /**
     * @param array<mixed> $configuration
     *
     * @return list<array<mixed>>
     */
    public function of(array $configuration, string $section): array
    {
        $sections = is_array($configuration[$section] ?? null) ? [$configuration[$section]] : [];

        foreach ($configuration as $key => $environment) {
            if (str_starts_with((string) $key, YamlRoutes::ENVIRONMENT_PREFIX) && is_array($environment)) {
                $sections = [...$sections, ...$this->of($environment, $section)];
            }
        }

        return $sections;
    }
}
