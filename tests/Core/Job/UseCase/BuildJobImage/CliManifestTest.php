<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\UseCase\BuildJobImage\CliManifest;
use Intakt\Core\Job\UseCase\BuildJobImage\JobImageNotBuilt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CliManifest::class)]
#[UsesClass(JobImageNotBuilt::class)]
final class CliManifestTest extends TestCase
{
    private string $manifest = '';

    public function testEachDependencyIsInstalledAtItsExactVersion(): void
    {
        $this->givenTheManifest('{"dependencies": {"@scope/tool": "1.2.3", "other": "0.10.0-beta.2"}}');

        self::assertSame(['@scope/tool@1.2.3', 'other@0.10.0-beta.2'], CliManifest::installArgumentsFrom($this->manifest));
    }

    public function testAManifestThatCannotBeReadIsRefused(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->manifest, 'it cannot be read'));

        CliManifest::installArgumentsFrom($this->manifest);
    }

    public function testAManifestThatIsNoJsonIsRefused(): void
    {
        $this->givenTheManifest('{"dependencies": ');

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->manifest, 'it is not valid JSON: Syntax error'));

        CliManifest::installArgumentsFrom($this->manifest);
    }

    #[DataProvider('withoutDependencies')]
    public function testAManifestWithoutDependenciesIsRefused(string $json): void
    {
        $this->givenTheManifest($json);

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->manifest, 'it names no dependencies'));

        CliManifest::installArgumentsFrom($this->manifest);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withoutDependencies(): iterable
    {
        yield 'no key' => ['{"name": "tools"}'];
        yield 'empty' => ['{"dependencies": {}}'];
        yield 'not an object' => ['{"dependencies": "tool"}'];
        yield 'not an object at the top' => ['"tool"'];
    }

    #[DataProvider('notExact')]
    public function testADependencyWithoutAnExactVersionIsRefused(mixed $version): void
    {
        $this->givenTheManifest(json_encode(['dependencies' => ['tool' => $version]], JSON_THROW_ON_ERROR));

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->manifest, 'tool has no exact version'));

        CliManifest::installArgumentsFrom($this->manifest);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notExact(): iterable
    {
        yield 'caret range' => ['^1.2.3'];
        yield 'tilde range' => ['~1.2.3'];
        yield 'two numbers' => ['1.2'];
        yield 'tag' => ['latest'];
        yield 'url' => ['https://example.com/tool.tgz'];
        yield 'shell word' => ['1.2.3; id'];
        yield 'trailing newline' => ["1.2.3\n"];
        yield 'not text' => [123];
    }

    #[DataProvider('notPackageNames')]
    public function testADependencyThatIsNoNpmPackageNameIsRefused(string $package): void
    {
        $this->givenTheManifest(json_encode(['dependencies' => [$package => '1.2.3']], JSON_THROW_ON_ERROR));

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->manifest, sprintf('"%s" is not an npm package name', $package)));

        CliManifest::installArgumentsFrom($this->manifest);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPackageNames(): iterable
    {
        yield 'shell word' => ['tool;id'];
        yield 'uppercase' => ['Tool'];
        yield 'scope without name' => ['@scope/'];
        yield 'number' => ['7'];
        yield 'trailing newline' => ["tool\n"];
    }

    public function testTheExecutablesAreTheOnesTheLockRecordsForEachDependency(): void
    {
        $this->givenTheManifest('{"dependencies": {"@scope/tool": "1.2.3", "other": "0.10.0"}}');
        $this->givenTheLock(['packages' => ['node_modules/@scope/tool' => ['version' => '1.2.3', 'bin' => ['tool' => 'cli.js']], 'node_modules/other' => ['version' => '0.10.0', 'bin' => ['other' => 'a.js', 'other-two' => 'b.js']], 'node_modules/nested' => ['bin' => ['nested' => 'c.js']]]]);

        self::assertSame(['tool', 'other', 'other-two'], CliManifest::executablesFrom($this->manifest));
    }

    public function testALockThatCannotBeReadIsRefused(): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "1.2.3"}}');

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->lock(), 'it cannot be read'));

        CliManifest::executablesFrom($this->manifest);
    }

    public function testALockThatIsNoJsonIsRefused(): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "1.2.3"}}');
        new Filesystem()->dumpFile($this->lock(), '{"packages": ');

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->lock(), 'it is not valid JSON: Syntax error'));

        CliManifest::executablesFrom($this->manifest);
    }

    /**
     * @param array<mixed> $lock
     */
    #[DataProvider('withoutExecutables')]
    public function testADependencyWhoseExecutablesTheLockDoesNotRecordIsRefused(array $lock): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "1.2.3"}}');
        $this->givenTheLock($lock);

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->lock(), 'it records no executable of tool'));

        CliManifest::executablesFrom($this->manifest);
    }

    public function testALockThatPinsAnotherVersionThanTheManifestIsRefused(): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "2.0.0"}}');
        $this->givenTheLock(['packages' => ['node_modules/tool' => ['version' => '1.0.0', 'bin' => ['codex' => 'cli.js']]]]);

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->lock(), 'it does not lock tool at 2.0.0'));

        CliManifest::executablesFrom($this->manifest);
    }

    public function testALockThatRecordsAnotherPackageUnderTheNameIsRefused(): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "1.2.3"}}');
        $this->givenTheLock(['packages' => ['node_modules/tool' => ['name' => 'other-tool', 'version' => '1.2.3', 'bin' => ['codex' => 'cli.js']]]]);

        $this->expectExceptionObject(JobImageNotBuilt::unusableCliManifest($this->lock(), 'it locks another package than tool under its name'));

        CliManifest::executablesFrom($this->manifest);
    }

    public function testATargetInsideThePackageAndAMatchingNameAreAccepted(): void
    {
        $this->givenTheManifest('{"dependencies": {"tool": "1.2.3"}}');
        $this->givenTheLock(['packages' => ['node_modules/tool' => ['name' => 'tool', 'version' => '1.2.3', 'bin' => ['codex' => './bin/../cli.js', 'tool' => 'bin/tool']]]]);

        self::assertSame(['codex', 'tool'], CliManifest::executablesFrom($this->manifest));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function withoutExecutables(): iterable
    {
        yield 'no packages' => [['lockfileVersion' => 3]];
        yield 'package missing' => [['packages' => ['node_modules/other' => ['bin' => ['other' => 'cli.js']]]]];
        yield 'no bin' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3']]]];
        yield 'empty bin' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => []]]]];
        yield 'bin not an object' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => 'cli.js']]]];
        yield 'executable that is a path' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['../tool' => 'cli.js']]]]];
        yield 'executable without a target' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => null]]]]];
        yield 'executable with an empty target' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => '']]]]];
        yield 'executable whose target is not a path' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => ['cli.js']]]]]];
        yield 'executable whose target is the package folder' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => '.']]]]];
        yield 'executable whose target is the root' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => '/']]]]];
        yield 'executable whose target climbs back to the package folder' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => 'bin/..']]]]];
        yield 'executable whose target leaves the package' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => '../other/cli.js']]]]];
        yield 'executable whose target is an absolute path' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => '/usr/bin/env']]]]];
        yield 'executable whose target climbs back with a backslash' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => 'bin\\..']]]]];
        yield 'executable whose target holds a backslash' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => 'a\\b']]]]];
        yield 'executable whose target holds a NUL byte' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => "cli.js\0"]]]]];
        yield 'executable whose target is a folder' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['codex' => 'bin/']]]]];
        yield 'one good executable and one without a target' => [['packages' => ['node_modules/tool' => ['version' => '1.2.3', 'bin' => ['tool' => 'cli.js', 'codex' => null]]]]];
    }

    protected function setUp(): void
    {
        $this->manifest = sys_get_temp_dir().'/intakt-cli-manifest-'.bin2hex(random_bytes(4)).'/package.json';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove(dirname($this->manifest));
    }

    private function givenTheManifest(string $json): void
    {
        new Filesystem()->dumpFile($this->manifest, $json);
    }

    /**
     * @param array<mixed> $lock
     */
    private function givenTheLock(array $lock): void
    {
        new Filesystem()->dumpFile($this->lock(), json_encode($lock, JSON_THROW_ON_ERROR));
    }

    private function lock(): string
    {
        return dirname($this->manifest).'/package-lock.json';
    }
}
