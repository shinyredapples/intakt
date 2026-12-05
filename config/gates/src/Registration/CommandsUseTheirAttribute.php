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

        $findings = [];
        $commands = [];

        // Because a tag without a command takes the attribute's name in Symfony, it names nothing to compare; a command may hold aliases after a bar and an empty mark of a hidden command.
        foreach ($tags as $tag) {
            $command = is_array($tag) && is_array($tag['parameters'] ?? null) && self::TAG === ($tag['name'] ?? null) ? ($tag['parameters']['command'] ?? null) : null;

            if (is_string($command)) {
                array_push($commands, ...$this->namesIn($command));
            } elseif (null !== $command) {
                // Because how Symfony turns a number into a command name is not the gate's to guess, a name that is no string is refused without converting it.
                $findings[] = sprintf('Command service "%s" of %s is tagged %s with a command name that is not a string (%s). Declare the name in #[AsCommand(name: ...)] or its aliases, and remove it from config or write it there as a string that matches.', $id, $class, self::TAG, get_debug_type($command));
            }
        }

        foreach (array_values(array_diff($commands, $attribute['names'])) as $command) {
            $findings[] = sprintf('Command service "%s" of %s is tagged %s with the command "%s", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.', $id, $class, self::TAG, $command);
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $command): array
    {
        return array_values(array_filter(explode('|', $command), static fn (string $part): bool => '' !== $part));
    }
}
