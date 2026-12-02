<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\BootedConsole;
use stdClass;

final readonly class CommandsRegisteredByAttribute
{
    // Because the declared #[AsCommand] is only known to the code the booted console loads, each listed class is answered with the class it reflects to and the names of its attribute, the name and the aliases Symfony folds into one list split on a bar, without the empty mark of a hidden command, or none for a class without the attribute; every name is autoloaded before one is read, since loading a later class may declare an earlier name's alias.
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

    public function __construct(private BootedConsole $console)
    {
    }

    /**
     * @return list<string>|string
     */
    public function findings(): array|string
    {
        $listing = $this->console->commands();

        if (is_string($listing)) {
            return $listing;
        }

        $rule = new CommandsUseTheirAttribute($listing);
        $classes = $rule->classes();

        if ([] === $classes) {
            return [];
        }

        $answer = $this->console->answerAtShutdown(self::READ_COMMAND_ATTRIBUTES, $classes);

        if (is_string($answer)) {
            return 'the #[AsCommand] attributes of the commands could not be read in the booted console, so commands registered in config cannot be told from attribute commands: '.$answer;
        }

        $attributes = $this->attributesIn($answer->commands ?? null);

        return null === $attributes ? 'the answer holds no #[AsCommand] names for the commands' : $rule->findingsIn($attributes);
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
