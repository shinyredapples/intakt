<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\BootedConsole;
use stdClass;

final readonly class CommandsRegisteredByAttribute
{
    // Because the attribute can only be read in the booted console, and every class is autoloaded before any is read, since loading a later class may declare an earlier one's alias.
    private const string READ_COMMAND_ATTRIBUTES = <<<'PHP'
        <?php

        use Symfony\Component\Console\Attribute\AsCommand;

        register_shutdown_function(static function (): void {
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            array_map(class_exists(...), $names);
            $read = [];
            foreach (array_filter($names, static fn (string $name): bool => class_exists($name, false)) as $spelled) {
                $reflection = new ReflectionClass($spelled);
                $attributes = $reflection->getAttributes(AsCommand::class);
                $declared = [] === $attributes ? null : array_values(array_filter(explode('|', $attributes[0]->newInstance()->name), static fn (string $part): bool => '' !== $part));
                $read[] = ['spelled' => $spelled, 'class' => $reflection->getName(), 'names' => $declared];
            }
            file_put_contents(%2$s, json_encode(['commands' => $read], JSON_THROW_ON_ERROR));
        });

        PHP;

    private const string NO_DEFINITIONS = 'debug:container printed no command definitions with a class and tags each, so the commands cannot be read';

    public function __construct(private BootedConsole $console)
    {
    }

    /**
     * @return list<string>|string
     */
    public function findings(): array|string
    {
        $listings = $this->console->commandListings();

        if (is_string($listings)) {
            return $listings;
        }

        $definitions = CommandDefinitions::mergedFrom($listings);

        if (null === $definitions) {
            return self::NO_DEFINITIONS;
        }

        $rule = new CommandsUseTheirAttribute($definitions);
        $classes = $rule->classes();

        if ([] === $classes) {
            return [];
        }

        $answer = $this->console->answerAtShutdown(self::READ_COMMAND_ATTRIBUTES, $classes);

        if (is_string($answer)) {
            return 'the #[AsCommand] attributes of the commands could not be read in the booted console, so commands registered in config cannot be told from attribute commands: '.$answer;
        }

        $attributes = $this->attributesIn($answer->commands ?? null);

        if (null === $attributes) {
            return 'the answer holds no #[AsCommand] names for the commands';
        }

        return $rule->findingsIn($attributes) ?? self::NO_DEFINITIONS;
    }

    /**
     * @return array<string, array{class: string, names: list<string>|null}>|null
     */
    private function attributesIn(mixed $commands): ?array
    {
        $attributes = [];

        foreach (is_array($commands) ? $commands : [null] as $read) {
            $attribute = $this->attributeOf($read);

            if (null === $attribute) {
                return null;
            }

            $attributes[$attribute['spelled']] = ['class' => $attribute['class'], 'names' => $attribute['names']];
        }

        return $attributes;
    }

    /**
     * @return array{spelled: string, class: string, names: list<string>|null}|null
     */
    private function attributeOf(mixed $read): ?array
    {
        if (!$read instanceof stdClass || !is_string($read->spelled ?? null) || !is_string($read->class ?? null)) {
            return null;
        }

        $names = $read->names ?? null;

        if (null === $names) {
            return ['spelled' => $read->spelled, 'class' => $read->class, 'names' => null];
        }

        return is_array($names) && array_is_list($names) && $names === array_filter($names, is_string(...)) ? ['spelled' => $read->spelled, 'class' => $read->class, 'names' => $names] : null;
    }
}
