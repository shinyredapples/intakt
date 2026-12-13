<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\ConsoleErrors;
use Intakt\Gates\Registration\CommandDefinitions;
use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Registration\CommandsUseTheirAttribute;
use Intakt\Gates\RegistrationGate;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RegistrationGate::class)]
#[CoversClass(CommandsRegisteredByAttribute::class)]
#[CoversClass(CommandDefinitions::class)]
#[CoversClass(CommandsUseTheirAttribute::class)]
#[UsesClass(RoutesUseTheirAttributes::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateCommandsTest extends RegistrationGateTestCase
{
    public function testAnApplicationCommandTaggedInConfigWithoutTheAttributeFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox("final class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n    protected function configure(): void\n    {\n        \$this->setName('probe:run');\n    }\n}", "->tag('console.command', ['command' => 'probe:run'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service console.command, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.'], $result->findings);
    }

    public function testAnApplicationCommandWhoseConfigTagNamesAnotherCommandFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), "->tag('console.command', ['command' => 'probe:other'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand is tagged console.command with the command "probe:other", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function numericCommandTags(): iterable
    {
        yield 'an integer' => ['123', 'int'];
        yield 'a float' => ['1.5', 'float'];
        yield 'the integer zero' => ['0', 'int'];
        yield 'a whole float the listing prints as an integer' => ['100000000000000.0', 'int'];
    }

    #[DataProvider('numericCommandTags')]
    public function testAnApplicationCommandWhoseConfigTagNamesANumberFailsTheGateEvenWhenItsAttributeDeclaresThatAlias(string $number, string $type): void
    {
        $sandbox = $this->commandSandbox("#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['".$number."'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => ".$number.'])');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand is tagged console.command with a command name that is not a string ('.$type.'). Declare the name in #[AsCommand(name: ...)] or its aliases, and remove it from config or write it there as a string that matches.'], $result->findings);
    }

    public function testAnApplicationCommandWhoseConfigTagNamesItsAliasAsAStringPassesTheGate(): void
    {
        $sandbox = $this->commandSandbox("#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['123'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => '123'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([], $result->findings);
    }

    public function testApplicationCommandsRegisteredWithTheAttributePassTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), '->autoconfigure()');

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testACommandTaggedInConfigWithAnAliasOfItsAttributePassesTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), "->tag('console.command', ['command' => 'probe'])");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAVendorCommandTaggedInConfigIsNoFinding(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set('vendor.command', \\Symfony\\Component\\Console\\Command\\HelpCommand::class)->tag('console.command', ['command' => 'vendor:help']);\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAVendorCommandTaggedInConfigWithACommandThatIsNoStringIsNoFinding(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set('vendor.command', \\Symfony\\Component\\Console\\Command\\HelpCommand::class)->tag('console.command', ['command' => true]);\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertTrue($result->isPassing(), $result->toJson());
    }

    public function testAHiddenApplicationCommandTaggedInConfigWithoutTheAttributeFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox("final class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => 'probe:run'])", '.probe.command');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service ".probe.command" of Intakt\Core\Probe\ProbeCommand could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service console.command, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCommandListings(): iterable
    {
        yield 'no definitions' => ['{"definitions":null}'];
        yield 'a definition without a class' => ['{"definitions":{"probe.command":{"tags":[]}}}'];
        yield 'a definition without tags' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand"}}}'];
        yield 'a command tag holding a list' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand","tags":[{"name":"console.command","parameters":{"command":["probe:run"]}}]}}}'];
        yield 'a command tag holding a bool' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand","tags":[{"name":"console.command","parameters":{"command":true}}]}}}'];
    }

    #[DataProvider('malformedCommandListings')]
    public function testACommandListingWithoutReadableDefinitionsFailsTheGate(string $listing): void
    {
        $sandbox = $this->attributeSandbox();
        $console = (string) file_get_contents($sandbox->root.'/bin/console');
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', "if (in_array('--tag=console.command', \$argv, true)) {\n    echo ".var_export($listing, true).";\n    exit(0);\n}\n\$input = new ArgvInput();", $console));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container printed no command definitions with a class and tags each, so the commands cannot be read', $run->findingsOf('registration'));
    }

    public function testACommandListingThatThrowsFailsTheGateWithItsExitCodeAlone(): void
    {
        $sandbox = $this->attributeSandbox();
        $console = (string) file_get_contents($sandbox->root.'/bin/console');
        $sandbox->write('src/ListingFailure.php', "<?php return new \\RuntimeException('configuration value: fixture-sensitive-value');\n");
        $failure = "if (in_array('--tag=console.command', \$argv, true)) {\n    new \\Symfony\\Component\\Console\\Application()->renderThrowable(require dirname(__DIR__).'/src/ListingFailure.php', new \\Symfony\\Component\\Console\\Output\\ConsoleOutput()->getErrorOutput());\n    exit(1);\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failure, $console));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('ListingFailure.php', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->findingsOf('registration'));
    }

    private function commandSandbox(string $class, string $registration, string $id = 'probe.command'): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        file_put_contents($sandbox->root.'/src/ProbeCommand.php', "<?php\n\nnamespace Intakt\\Core\\Probe;\n\n".$class."\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "require_once __DIR__.'/ProbeCommand.php';\n\nfinal class Kernel");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set(".var_export($id, true).", 'Intakt\\Core\\Probe\\ProbeCommand')".$registration.";\n");

        return $sandbox;
    }

    private function attributeCommand(): string
    {
        return "#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['probe'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}";
    }
}
