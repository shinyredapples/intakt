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
    private string $root = '';

    public function testACapabilityOnAProgramIsRemoved(): void
    {
        $this->givenTheTools(setcapRemoves: true);
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/bin/frankenphp'));
    }

    public function testACapabilityThatStaysFailsTheBuildAndNamesTheFile(): void
    {
        $this->givenTheTools(setcapRemoves: false);
        $this->givenAProgram('/bin/frankenphp', capability: true);
        $this->givenAProgram('/bin/plain', capability: false);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("file capabilities left on: %s/bin/frankenphp\n", $this->root), $process->getErrorOutput());
    }

    public function testALinkIsResolvedToItsTarget(): void
    {
        $this->givenTheTools(setcapRemoves: true);
        $this->givenAProgram('/elsewhere/frankenphp', capability: true);
        new Filesystem()->symlink($this->root.'/elsewhere/frankenphp', $this->root.'/bin/frankenphp');

        $process = $this->runTheStep();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertFalse($this->hasCapability('/elsewhere/frankenphp'));
    }

    public function testAHiddenProgramIsCovered(): void
    {
        $this->givenTheTools(setcapRemoves: false);
        $this->givenAProgram('/bin/.hidden', capability: true);
        $this->givenAProgram('/bin/..twodots', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("file capabilities left on: %1\$s/bin/.hidden %1\$s/bin/..twodots\n", $this->root), $process->getErrorOutput());
    }

    public function testAnEmptyPathEntryIsTheWorkingFolder(): void
    {
        $this->givenTheTools(setcapRemoves: false);
        $this->givenAProgram('/work/frankenphp', capability: true);

        $leading = $this->runTheStep(':'.$this->path());
        $trailing = $this->runTheStep($this->path().':');

        self::assertSame("file capabilities left on: ./frankenphp\n", $leading->getErrorOutput());
        self::assertSame("file capabilities left on: ./frankenphp\n", $trailing->getErrorOutput());
    }

    public function testAFailedGetcapFailsTheBuildAndNamesTheFile(): void
    {
        $this->givenTheTools(
            setcapRemoves: true,
            getcapFailsOn: 'frankenphp',
        );
        $this->givenAProgram('/bin/frankenphp', capability: true);

        $process = $this->runTheStep();

        self::assertSame(1, $process->getExitCode());
        self::assertSame(sprintf("getcap failed on %s/bin/frankenphp\n", $this->root), $process->getErrorOutput());
        self::assertTrue($this->hasCapability('/bin/frankenphp'));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-file-caps-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->root.'/bin', $this->root.'/tools', $this->root.'/elsewhere', $this->root.'/work']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function givenTheTools(bool $setcapRemoves, string $getcapFailsOn = 'no-such-file'): void
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/tools/getcap', sprintf("#!/bin/sh\ncase \"\$1\" in */%s) exit 1 ;; esac\nif [ -s \"\$1.cap\" ]; then echo \"\$1 cap_net_bind_service=ep\"; fi\n", $getcapFailsOn));
        $filesystem->dumpFile($this->root.'/tools/setcap', $setcapRemoves ? "#!/bin/sh\n[ \"\$1\" = -r ] && : > \"\$2.cap\"\n" : "#!/bin/sh\n");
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
        $step = preg_replace('/^RUN /', '', implode("\n", JobTools::withoutFileCapabilities()));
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
