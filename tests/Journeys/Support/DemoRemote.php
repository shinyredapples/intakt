<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Sets up what a real install has around it before a task is picked: the remote with the sample project's main, the orchestrator's key, and what the scripted builder and check hand back.
final readonly class DemoRemote
{
    private const array BUILDER = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com', '-c', 'commit.gpgsign=false'];
    private const int SECONDS = 30;

    public function __construct(
        private TaskForge $forge,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    // Main alone, because the sample's own change would be a second branch no task of this forge asked for.
    public function createFrom(string $sampleRepository): void
    {
        $this->run(['git', 'clone', '--quiet', '--bare', '--single-branch', '--branch', TaskForge::MAIN, '--', $sampleRepository, $this->forge->remote()], $this->forge->directory);
        $this->run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->forge->directory.'/signing_key'], $this->forge->directory);
    }

    public function jobOutput(): string
    {
        return $this->forge->directory.'/job-output';
    }

    // One folder for both jobs, because the scripted runner serves the same files to the build and to its check.
    /**
     * @param array<string, string> $files
     */
    public function scriptTheBuild(string $branch, string $title, array $files): void
    {
        $work = $this->forge->directory.'/work';
        $this->run(['git', 'clone', '--quiet', '--', $this->forge->remote(), $work], $this->forge->directory);
        $this->run(['git', 'switch', '--quiet', '--create', $branch], $work);

        foreach ($files as $path => $content) {
            $this->filesystem->dumpFile($work.'/'.$path, $content);
        }

        $this->run(['git', 'add', '--all'], $work);
        $this->run(['git', ...self::BUILDER, 'commit', '--quiet', '--message', $title], $work);
        $this->filesystem->mkdir($this->jobOutput());
        $this->run(['git', 'bundle', 'create', '--quiet', $this->jobOutput().'/'.RunBuildJob::BUNDLE, $branch, '^origin/'.TaskForge::MAIN], $work);
        $this->filesystem->dumpFile($this->jobOutput().'/'.RunBuildJob::PULL_REQUEST_TEXT, $title."\n\nBuilt for the demo task.\n");
        $this->filesystem->dumpFile($this->jobOutput().'/'.RunCheckJob::RESULT, "passed\n");
        $this->filesystem->dumpFile($this->jobOutput().'/'.RunCheckJob::LOG, "ok\n");
        $this->filesystem->remove($work);
    }

    /**
     * @param list<string> $command
     */
    private function run(array $command, string $directory): void
    {
        new Process($command, $directory, timeout: self::SECONDS)->mustRun();
    }
}
