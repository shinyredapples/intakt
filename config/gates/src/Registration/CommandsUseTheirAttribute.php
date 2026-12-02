<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class CommandsUseTheirAttribute
{
    private const string OWN_NAMESPACE = 'intakt\\';

    private const string TAG = 'console.command';

    /**
     * @param array<mixed> $listing
     */
    public function __construct(private array $listing)
    {
    }

    /**
     * @return list<string>
     */
    public function classes(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (array $definition): ?string => is_string($definition['class'] ?? null) ? $definition['class'] : null, $this->definitions()), static fn (?string $class): bool => null !== $class && '' !== $class)));
    }

    /**
     * @param array<string, array{class: string, names: list<string>|null}> $attributes
     *
     * @return list<string>
     */
    public function findingsIn(array $attributes): array
    {
        $findings = [];

        foreach ($this->definitions() as $id => $definition) {
            $spelled = is_string($definition['class'] ?? null) ? $definition['class'] : '';

            array_push($findings, ...$this->findingsOf((string) $id, $definition, $attributes[$spelled] ?? ['class' => $spelled, 'names' => null]));
        }

        return $findings;
    }

    /**
     * @param array<mixed>                                   $definition
     * @param array{class: string, names: list<string>|null} $attribute
     *
     * @return list<string>
     */
    private function findingsOf(string $id, array $definition, array $attribute): array
    {
        $class = $attribute['class'];

        // Because a vendor command is never the application's to register, only the class the console reflects to is judged.
        if (0 !== strncasecmp($class, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE))) {
            return [];
        }

        if (null === $attribute['names']) {
            return [sprintf('Command service "%s" of %s could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service %s, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.', $id, $class, self::TAG)];
        }

        $unknown = array_diff($this->commandsOf($definition), $attribute['names']);

        return array_map(static fn (string $command): string => sprintf('Command service "%s" of %s is tagged %s with the command "%s", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.', $id, $class, self::TAG, $command), array_values($unknown));
    }

    /**
     * @return array<array-key, array<mixed>>
     */
    private function definitions(): array
    {
        $definitions = $this->listing['definitions'] ?? [];

        return is_array($definitions) ? array_filter($definitions, is_array(...)) : [];
    }

    /**
     * @param array<mixed> $definition
     *
     * @return list<string>
     */
    private function commandsOf(array $definition): array
    {
        $tags = $definition['tags'] ?? [];
        $commands = [];

        // Because a tag without a command takes the attribute's name in Symfony, it names nothing to compare; a command may hold aliases after a bar and an empty mark of a hidden command.
        foreach (is_array($tags) ? $tags : [] as $tag) {
            $command = is_array($tag) && is_array($tag['parameters'] ?? null) && self::TAG === ($tag['name'] ?? null) ? ($tag['parameters']['command'] ?? null) : null;

            if (is_string($command)) {
                array_push($commands, ...array_filter(explode('|', $command), static fn (string $part): bool => '' !== $part));
            }
        }

        return $commands;
    }
}
