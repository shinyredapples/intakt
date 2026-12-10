<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\UseCase\BuildJobImage\JobTools;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The capability step's shell runs here as it runs in the build, with stand-ins for getcap and setcap that keep a file's capability in "<file>.cap" (#4714).
#[CoversClass(JobTools::class)]
final class JobToolsTest extends TestCase
{
    private const string SETCAP_REMOVES = "#!/bin/sh\n[ \"\$1\" = -r ] && : > \"\$2.cap\"\n";
    private const string SETCAP_KEEPS = "#!/bin/sh\n";
    private const string SETCAP_FAILS = "#!/bin/sh\nexit 3\n";

    private string $root = '';

    public function testACapabilityOnAProgramIsRemoved(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_REMOVES);
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/bin/frankenphp'));
    }

    public function testACapabilityThatStaysFailsTheBuildAndNamesTheFile(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_KEEPS);
        $this->givenAProgram('/bin/frankenphp', capability: true);
        $this->givenAProgram('/bin/plain', capability: false);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("file capabilities left on: %s/bin/frankenphp\n", $this->root), $process->getErrorOutput());
    }

    public function testALinkIsResolvedToItsTarget(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_REMOVES);
        $this->givenAProgram('/elsewhere/frankenphp', capability: true);
        new Filesystem()->symlink($this->root.'/elsewhere/frankenphp', $this->root.'/bin/frankenphp');

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/elsewhere/frankenphp'));
    }

    public function testAHiddenProgramIsCovered(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_REMOVES);
        $this->givenAProgram('/bin/.hidden', capability: true);
        $this->givenAProgram('/bin/..twodots', capability: true);

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/bin/.hidden'));
        self::assertFalse($this->hasCapability('/bin/..twodots'));
    }

    public function testAHiddenProgramThatKeepsItsCapabilityFailsTheBuild(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_KEEPS);
        $this->givenAProgram('/bin/.hidden', capability: true);
        $this->givenAProgram('/bin/..twodots', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("file capabilities left on: %1\$s/bin/.hidden %1\$s/bin/..twodots\n", $this->root), $process->getErrorOutput());
    }

    public function testEmptyAndRelativePathEntriesAreSkipped(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_KEEPS);
        $this->givenAProgram('/work/frankenphp', capability: true);
        $this->givenAProgram('/work/bin/frankenphp', capability: true);

        foreach ([':'.$this->path(), $this->path().':', $this->root.'/tools::'.$this->root.'/bin', $this->path().':.', $this->path().':bin'] as $path) {
            $process = $this->runTheStep($path);

            self::assertSame(0, $process->getExitCode(), $path.': '.$process->getErrorOutput());
        }
        self::assertTrue($this->hasCapability('/work/frankenphp'));
        self::assertTrue($this->hasCapability('/work/bin/frankenphp'));
    }

    public function testAPathFolderWithGlobCharactersIsReadAsItself(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_REMOVES);
        $this->givenAProgram('/[bin]/frankenphp', capability: true);
        $this->givenAProgram('/b/plain', capability: false);

        $process = $this->runTheStep($this->root.'/tools:'.$this->root.'/[bin]');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/[bin]/frankenphp'));
    }

    public function testAPathFolderWithGlobCharactersThatKeepsACapabilityFailsTheBuild(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_KEEPS);
        $this->givenAProgram('/[bin]/frankenphp', capability: true);
        $this->givenAProgram('/b/plain', capability: false);

        $process = $this->runTheStep($this->root.'/tools:'.$this->root.'/[bin]');

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("file capabilities left on: %s/[bin]/frankenphp\n", $this->root), $process->getErrorOutput());
    }

    public function testALinkToANameEndingInANewlineReachesThatFile(): void
    {
        $this->givenTheTools(setcap: self::SETCAP_REMOVES);
        $this->givenAProgram("/elsewhere/frankenphp\n", capability: true);
        $this->givenAProgram('/elsewhere/frankenphp', capability: false);
        new Filesystem()->symlink($this->root."/elsewhere/frankenphp\n", $this->root.'/bin/frankenphp');

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability("/elsewhere/frankenphp\n"));
    }

    public function testAFailedSetcapFailsTheBuildAndNamesTheFile(): void
    {
        $this->givenTheTools(
            setcap: self::SETCAP_FAILS,
        );
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("setcap failed on %s/bin/frankenphp\n", $this->root), $process->getErrorOutput());
        self::assertTrue($this->hasCapability('/bin/frankenphp'));
    }

    public function testAFailedGetcapFailsTheBuildAndNamesTheFile(): void
    {
        $this->givenTheTools(
            setcap: self::SETCAP_REMOVES,
            getcapFailsOn: 'frankenphp',
        );
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("getcap failed on %s/bin/frankenphp\n", $this->root), $process->getErrorOutput());
        self::assertTrue($this->hasCapability('/bin/frankenphp'));
    }

    public function testAGetcapDiagnosticOnAZeroExitFailsTheBuild(): void
    {
        $this->givenTheTools(
            setcap: self::SETCAP_REMOVES,
            getcapWarnsOn: 'frankenphp',
        );
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("getcap failed on %1\$s/bin/frankenphp: Failed to get capabilities of file '%1\$s/bin/frankenphp'\n", $this->root), $process->getErrorOutput());
        self::assertTrue($this->hasCapability('/bin/frankenphp'));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-file-caps-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->root.'/bin', $this->root.'/tools', $this->root.'/elsewhere', $this->root.'/work', $this->root.'/b']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function givenTheTools(string $setcap, string $getcapFailsOn = 'no-such-file', string $getcapWarnsOn = 'no-such-file'): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/tools/getcap', sprintf("#!/bin/sh\ncase \"\$1\" in */%s) exit 1 ;; */%s) echo \"Failed to get capabilities of file '\$1'\" >&2; exit 0 ;; esac\nif [ -s \"\$1.cap\" ]; then echo \"\$1 cap_net_bind_service=ep\"; fi\n", $getcapFailsOn, $getcapWarnsOn));
        $filesystem->dumpFile($this->root.'/tools/setcap', $setcap);
        $filesystem->chmod([$this->root.'/tools/getcap', $this->root.'/tools/setcap'], 0o755);
        $filesystem->symlink(new ExecutableFinder()->find('readlink') ?? self::fail('readlink is missing.'), $this->root.'/tools/readlink');
    }

    private function givenAProgram(string $path, bool $capability): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.$path, "#!/bin/sh\n");
        $filesystem->chmod($this->root.$path, 0o755);
        if ($capability) {
            $filesystem->dumpFile($this->root.$path.'.cap', 'cap_net_bind_service=ep');
        }
    }

    private function runTheStep(?string $path = null): Process
    {
        $lines = JobTools::withoutFileCapabilities();
        self::assertSame('SHELL ["/bin/sh", "-c"]', array_shift($lines));
        $step = preg_replace('/^RUN /', '', implode("\n", $lines));
        $process = new Process(
            ['/bin/sh', '-c', (string) $step],
            cwd: $this->root.'/work',
            env: ['PATH' => $path ?? $this->path()],
        );
        $process->run();

        return $process;
    }

    private function path(): string
    {
        return $this->root.'/tools:'.$this->root.'/bin';
    }

    private function hasCapability(string $path): bool
    {
        return is_file($this->root.$path.'.cap') && '' !== file_get_contents($this->root.$path.'.cap');
    }
}
