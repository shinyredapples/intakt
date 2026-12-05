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
     * @return list<string>|null
     */
    public function findingsIn(array $attributes): ?array
    {
        // Because an application command's tag may hold a command that can be neither compared nor named, null tells the caller the listing is unreadable.
        $findings = [];

        foreach ($this->definitions as $id => $definition) {
            $spelled = $definition['class'];
            $found = $this->findingsOf((string) $id, $definition['tags'], $attributes[$spelled] ?? ['class' => $spelled, 'names' => null]);

            if (null === $found) {
                return null;
            }

            array_push($findings, ...$found);
        }

        return $findings;
    }

    /**
     * @param array<mixed>                                   $tags
     * @param array{class: string, names: list<string>|null} $attribute
     *
     * @return list<string>|null
     */
    private function findingsOf(string $id, array $tags, array $attribute): ?array
    {
        $class = $attribute['class'];

        // Because a vendor command is never the application's to register, only the class the console reflects to is judged, whatever its tags hold.
        if (0 !== strncasecmp($class, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE))) {
            return [];
        }

        $commands = $this->commandsOf($tags);

        // Because a command that is neither a string nor a number cannot be compared with the attribute, the listing is unreadable and the gate fails closed.
        if ([] !== array_filter($commands, static fn (mixed $command): bool => !is_string($command) && !is_int($command) && !is_float($command))) {
            return null;
        }

        if (null === $attribute['names']) {
            return [sprintf('Command service "%s" of %s could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service %s, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.', $id, $class, self::TAG)];
        }

        // Because how Symfony turns a number into a command name is not the gate's to guess, a name that is no string is refused without converting it.
        $findings = array_map(static fn (mixed $command): string => sprintf('Command service "%s" of %s is tagged %s with a command name that is not a string (%s). Declare the name in #[AsCommand(name: ...)] or its aliases, and remove it from config or write it there as a string that matches.', $id, $class, self::TAG, get_debug_type($command)), array_values(array_filter($commands, static fn (mixed $command): bool => !is_string($command))));
        $names = array_merge(...array_map($this->namesIn(...), array_values(array_filter($commands, is_string(...)))));

        foreach (array_values(array_diff($names, $attribute['names'])) as $command) {
            $findings[] = sprintf('Command service "%s" of %s is tagged %s with the command "%s", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.', $id, $class, self::TAG, $command);
        }

        return $findings;
    }

    /**
     * @param array<mixed> $tags
     *
     * @return list<mixed>
     */
    private function commandsOf(array $tags): array
    {
        $commands = [];

        // Because a tag without a command takes the attribute's name in Symfony, it names nothing to compare.
        foreach ($tags as $tag) {
            $commands[] = is_array($tag) && is_array($tag['parameters'] ?? null) && self::TAG === ($tag['name'] ?? null) ? ($tag['parameters']['command'] ?? null) : null;
        }

        return array_values(array_filter($commands, static fn (mixed $command): bool => null !== $command));
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $command): array
    {
        // Because a command may hold aliases after a bar and an empty mark of a hidden command, it is split and the empty parts dropped.
        return array_values(array_filter(explode('|', $command), static fn (string $part): bool => '' !== $part));
    }
}
