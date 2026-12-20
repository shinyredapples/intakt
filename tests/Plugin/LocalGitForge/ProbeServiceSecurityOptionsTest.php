<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

// The probe sandbox runs in the instance's own service, so only the documented service that runs probes may loosen Docker's defaults, and only as far as the sandbox needs (#5311).
#[CoversNothing]
final class ProbeServiceSecurityOptionsTest extends TestCase
{
    private const string SECTION = '### Running Intakt in Docker with job containers';
    private const array FORBIDDEN = ['seccomp=unconfined', 'privileged', 'cap_add', 'apparmor=unconfined'];

    public function testTheJobContainersComposeExampleRunsTheServiceWithTheProbeProfileAndUnmaskedSystemPaths(): void
    {
        $options = $this->exampleService()['security_opt'] ?? null;

        self::assertIsArray($options);
        self::assertContains('seccomp=./seccomp-probe.json', $options);
        self::assertContains('systempaths=unconfined', $options);
    }

    public function testTheJobContainersComposeExampleNeverUnconfinesSeccompRunsPrivilegedOrAddsCapabilities(): void
    {
        $example = $this->example();

        foreach (self::FORBIDDEN as $option) {
            self::assertStringNotContainsString($option, $example);
        }
    }

    public function testTheSetupCommandRunsTheServiceWithTheProbeProfileAndUnmaskedSystemPaths(): void
    {
        $command = $this->setupCommand();

        self::assertMatchesRegularExpression('#--security-opt seccomp=\S*seccomp-probe\.json #', $command);
        self::assertStringContainsString('--security-opt systempaths=unconfined ', $command);
    }

    public function testTheSetupCommandNeverUnconfinesSeccompOrAppArmorRunsPrivilegedOrAddsCapabilities(): void
    {
        $command = $this->setupCommand();

        foreach (['seccomp=unconfined', 'apparmor=unconfined', '--privileged', '--cap-add'] as $option) {
            self::assertStringNotContainsString($option, $command);
        }
    }

    public function testTheDemoComposeFileSetsNoSecurityOption(): void
    {
        $compose = new Filesystem()->readFile(dirname(__DIR__, 3).'/compose.yaml');

        foreach (['security_opt', 'seccomp', 'systempaths', ...self::FORBIDDEN] as $option) {
            self::assertStringNotContainsString($option, $compose);
        }
    }

    /**
     * @return array<mixed>
     */
    private function exampleService(): array
    {
        $compose = Yaml::parse($this->example());
        self::assertIsArray($compose);
        $services = $compose['services'] ?? null;
        self::assertIsArray($services);
        $service = $services['intakt'] ?? null;
        self::assertIsArray($service);

        return $service;
    }

    private function setupCommand(): string
    {
        $setup = new Filesystem()->readFile(dirname(__DIR__, 3).'/docs/design/05-architecture/11-setup.md');
        preg_match('/^docker run .+$/m', $setup, $command);
        $line = $command[0] ?? null;
        self::assertIsString($line, 'The setup design has no "docker run" line.');

        return $line;
    }

    private function example(): string
    {
        $manual = new Filesystem()->readFile(dirname(__DIR__, 3).'/docs/reference/user-manual.md');
        $start = strpos($manual, "\n".self::SECTION."\n");
        self::assertIsInt($start, 'The user manual has no "'.self::SECTION.'" section.');
        preg_match('/```yaml\n(.*?)\n```/s', $manual, $example, 0, $start);

        return $example[1] ?? '';
    }
}
