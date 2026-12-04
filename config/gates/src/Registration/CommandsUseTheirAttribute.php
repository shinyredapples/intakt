<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class CommandsUseTheirAttribute
{
    private const string OWN_NAMESPACE = 'intakt\\';

    private const string TAG = 'console.command';

    /**
     * @param array<array-key, array{class: string, tags: array<mixed>}> $definitions
     */
    public function __construct(private array $definitions)
    {
    }

    /**
     * @return list<string>
     */
    public function classes(): array
    {
        return array_values(array_unique(array_column($this->definitions, 'class')));
    }

    /**
     * @param array<string, array{class: string, names: list<string>|null}> $attributes
     *
     * @return list<string>
     */
    public function findingsIn(array $attributes): array
    {
        $findings = [];

        foreach ($this->definitions as $id => $definition) {
            $spelled = $definition['class'];

            array_push($findings, ...$this->findingsOf((string) $id, $definition['tags'], $attributes[$spelled] ?? ['class' => $spelled, 'names' => null]));
        }

        return $findings;
    }

    /**
     * @param array<mixed>                                   $tags
     * @param array{class: string, names: list<string>|null} $attribute
     *
     * @return list<string>
     */
    private function findingsOf(string $id, array $tags, array $attribute): array
    {
        $class = $attribute['class'];

        // Because a vendor command is never the application's to register, only the class the console reflects to is judged.
        if (0 !== strncasecmp($class, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE))) {
            return [];
        }

        if (null === $attribute['names']) {
            return [sprintf('Command service "%s" of %s could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service %s, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.', $id, $class, self::TAG)];
        }

        $unknown = array_diff($this->commandsOf($tags), $attribute['names']);

        return array_map(static fn (string $command): string => sprintf('Command service "%s" of %s is tagged %s with the command "%s", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.', $id, $class, self::TAG, $command), array_values($unknown));
    }

    /**
     * @param array<mixed> $tags
     *
     * @return list<string>
     */
    private function commandsOf(array $tags): array
    {
        $commands = [];

        // Because a tag without a command takes the attribute's name in Symfony, it names nothing to compare; a command may hold aliases after a bar and an empty mark of a hidden command.
        foreach ($tags as $tag) {
            $command = is_array($tag) && is_array($tag['parameters'] ?? null) && self::TAG === ($tag['name'] ?? null) ? ($tag['parameters']['command'] ?? null) : null;

            array_push($commands, ...$this->namesIn($command));
        }

        return $commands;
    }

    /**
     * @return list<string>
     */
    private function namesIn(mixed $command): array
    {
        // Because the JSON listing prints the float -0.0 as -0, which decodes as the integer 0, an integer 0 stands for either name and both must be declared.
        if (0 === $command) {
            return ['0', '-0'];
        }

        // Because Symfony registers a number under its string form, the gate compares that form.
        if (is_string($command) || is_int($command) || is_float($command)) {
            return array_values(array_filter(explode('|', (string) $command), static fn (string $part): bool => '' !== $part));
        }

        return [];
    }
}
