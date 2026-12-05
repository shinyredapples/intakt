<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\MachineAddressesGate;
use Intakt\Gates\MachineAddressLines;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(MachineAddressesGate::class)]
#[UsesClass(MachineAddressLines::class)]
#[UsesClass(Workspace::class)]
final class MachineAddressesGateTest extends SandboxTestCase
{
    public function testATreeWithoutMachineAddressesPasses(): void
    {
        $sandbox = $this->sandboxWithFile('docs/setup.md', "Open http://localhost:8080 or 192.0.2.10, then run `bin/console` in the project folder.\n");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->passed('addresses'), $run->output());
    }

    public function testAPrivateAddressFailsNamingTheFileTheLineAndHowToComply(): void
    {
        $sandbox = $this->sandboxWithFile('config/hosts.yaml', "hosts:\n  db: 192.168.1.10\n");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->failed('addresses'), $run->output());
        self::assertStringContainsString('config/hosts.yaml:2: private network address 192.168.1.10; use localhost', $run->findingsOf('addresses'));
        self::assertStringContainsString('(rule: no addresses of real networks and no machine paths in the repository)', $run->findingsOf('addresses'));
    }

    public function testAHostPathFailsNamingTheFileAndTheLine(): void
    {
        $sandbox = $this->sandboxWithFile('tests/MirrorTest.php', "<?php\n\n\$mirror = '/srv/mirror/sample.git';\n");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->failed('addresses'), $run->output());
        self::assertStringContainsString('tests/MirrorTest.php:3: machine path /srv/mirror/sample.git', $run->findingsOf('addresses'));
    }

    public function testTheGatesOwnTestsAreExemptButAnotherTestIsNot(): void
    {
        $sandbox = $this->sandboxWithFile('tests/Gates/MachineAddressesGateTest.php', "<?php\n\n// 10.0.0.1 and /home/someone\n");
        $sandbox->write('tests/Gates/MachineAddressLinesTest.php', "<?php\n\n// 172.16.0.1\n");
        $sandbox->write('tests/Gates/OtherGateTest.php', "<?php\n\n// 10.0.0.1\n");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertStringContainsString('tests/Gates/OtherGateTest.php:3:', $run->findingsOf('addresses'));
        self::assertStringNotContainsString('tests/Gates/Machine', $run->findingsOf('addresses'));
    }

    public function testASymlinkToAHostPathFailsWithoutBeingFollowed(): void
    {
        $sandbox = $this->sandboxWithFile('README.md', "Read me.\n");
        $sandbox->symlink('data', '/srv/sample/data');
        $sandbox->commitAll('feat: link the data');

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->failed('addresses'), $run->output());
        self::assertStringContainsString('data:1: machine path /srv/sample/data', $run->findingsOf('addresses'));
    }

    public function testAPhpConcatenationPassesInAPhpFileButNotInAShellScript(): void
    {
        $sandbox = $this->sandboxWithFile('src/Paths.php', "<?php\n\n\$path = \$root.'/home/x';\n");
        $sandbox->write('bin/paths.sh', "sh -c 'cd \"\$1\"' . \"/home/x\"\n");
        $sandbox->commitAll('feat: add paths');

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertStringContainsString('bin/paths.sh:1: machine path /home/x', $run->findingsOf('addresses'));
        self::assertStringNotContainsString('src/Paths.php', $run->findingsOf('addresses'));
    }

    public function testABinaryFileIsNotRead(): void
    {
        $sandbox = $this->sandboxWithFile('public/logo.png', "\x89PNG\0\0 10.0.0.1 \0");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->passed('addresses'), $run->output());
    }

    public function testAnIgnoredFileIsNotRead(): void
    {
        $sandbox = $this->sandboxWithFile('.gitignore', "/PR.md\n");
        $sandbox->write('PR.md', "Ran on /home/someone\n");

        $run = $sandbox->runGate(new MachineAddressesGate());

        self::assertTrue($run->passed('addresses'), $run->output());
    }

    private function sandboxWithFile(string $path, string $contents): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write($path, $contents);
        $sandbox->commitAll('feat: add a file');

        return $sandbox;
    }
}
