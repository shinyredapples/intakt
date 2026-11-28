<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\Routing\OwnControllers;

final readonly class CommandsDeclaredByAttributes
{
    public const string TAG = 'console.command';

    /**
     * @var list<array{string, string, list<string>}>
     */
    private array $commands;

    /**
     * @param array<mixed> $definitions
     */
    public function __construct(array $definitions)
    {
        $commands = [];

        foreach ($definitions as $id => $definition) {
            $class = is_array($definition) && is_string($definition['class'] ?? null) ? ltrim($definition['class'], '\\') : null;

            // Because PHP class names ignore case, a service of intakt\... is an application class too; vendor commands are never findings. A numeric service ID such as "123" comes back from json_decode() as an integer key.
            if (null !== $class && 0 === strncasecmp($class, OwnControllers::OWN_NAMESPACE, strlen(OwnControllers::OWN_NAMESPACE))) {
                $commands[] = [(string) $id, $class, $this->commandNamesOf($definition['tags'] ?? [])];
            }
        }

        $this->commands = $commands;
    }

    /**
     * @return list<string>
     */
    public function ownClasses(): array
    {
        return array_values(array_unique(array_column($this->commands, 1)));
    }

    /**
     * @param array<string, list<string>> $declared
     *
     * @return list<string>
     */
    public function findingsWith(array $declared): array
    {
        $findings = [];

        foreach ($this->commands as [$id, $class, $names]) {
            $attributeNames = $declared[$class] ?? [];

            if ([] === $attributeNames) {
                $findings[] = sprintf("%s of service \"%s\" (%s) is registered in config: its class carries no #[AsCommand]. Commands of application classes use Symfony's attributes, so put #[AsCommand(name: '...')] on the class and remove the %s tag from the service config.", $this->labelOf($names), $id, $class, self::TAG);

                continue;
            }

            foreach (array_diff($names, $attributeNames) as $name) {
                $findings[] = sprintf("Command \"%s\" of service \"%s\" (%s) is registered in config: its #[AsCommand] declares only %s. Commands of application classes use Symfony's attributes, so name the command in #[AsCommand] (its name or aliases) and remove the %s tag from the service config.", $name, $id, $class, $this->quoted($attributeNames), self::TAG);
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private function commandNamesOf(mixed $tags): array
    {
        $names = [];

        foreach (is_array($tags) ? $tags : [] as $tag) {
            // Because Symfony reads a tag's command as the name and its aliases joined by "|", and a hidden command's name starts with one.
            $names = [...$names, ...array_filter(explode('|', $this->commandOf($tag)), static fn (string $name): bool => '' !== $name)];
        }

        return array_values(array_unique($names));
    }

    private function commandOf(mixed $tag): string
    {
        if (!is_array($tag) || self::TAG !== ($tag['name'] ?? null) || !is_array($tag['parameters'] ?? null)) {
            return '';
        }

        $command = $tag['parameters']['command'] ?? null;

        return is_string($command) ? $command : '';
    }

    /**
     * @param list<string> $names
     */
    private function labelOf(array $names): string
    {
        return [] === $names ? 'A command' : 'Command '.$this->quoted($names);
    }

    /**
     * @param list<string> $names
     */
    private function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', $names));
    }
}
