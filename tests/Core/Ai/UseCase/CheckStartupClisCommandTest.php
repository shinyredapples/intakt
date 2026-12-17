<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\UseCase;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ai\UseCase\CheckStartupClis\CheckStartupClisCommand;
use Intakt\Core\Job\Contract\ReviewImageClis;
use Intakt\Core\Job\Contract\ReviewImageClisUnknown;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CheckStartupClisCommand::class)]
#[UsesClass(CliCallSite::class)]
#[UsesClass(CliCallLocation::class)]
#[UsesClass(ProjectNames::class)]
#[UsesClass(Provider::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(ReviewImageClisUnknown::class)]
#[UsesClass(Tier::class)]
final class CheckStartupClisCommandTest extends TestCase
{
    private string $clis;

    private string|false $path;

    public function testAnInProcessTierWhoseCliIsMissingFailsAndNamesTheProjectTierAndCli(): void
    {
        $tester = $this->execute(Provider::ClaudeCode, [new CliCallSite('judge', CliCallLocation::InProcess)]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Project "alpha", tier "light": the claude CLI cannot run in Intakt\'s container (not found on PATH, or not executable); its callers in Intakt\'s own process: judge.', $this->flat($tester->getErrorOutput()));
    }

    public function testACliOnPathThatMayNotBeExecutedFailsAsNotExecutable(): void
    {
        $this->cli('claude', 'echo "2.1.330 (Claude Code)"');
        new Filesystem()->chmod($this->clis.'/claude', 0o644);

        $tester = $this->execute(Provider::ClaudeCode, [new CliCallSite('judge', CliCallLocation::InProcess)]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('not executable)', $this->flat($tester->getErrorOutput()));
    }

    public function testTheCheckedCliSeesNoneOfIntaktsOwnVariables(): void
    {
        $this->cli('claude', 'export -p > "${0%/*}/environment"');
        putenv('INTAKT_PROBE_SECRET=from-the-environment');
        $_ENV['INTAKT_PROBE_DOTENV'] = 'from-dotenv';

        try {
            $this->execute(Provider::ClaudeCode, [new CliCallSite('judge', CliCallLocation::InProcess)]);
        } finally {
            putenv('INTAKT_PROBE_SECRET');
            unset($_ENV['INTAKT_PROBE_DOTENV']);
        }

        $environment = (string) file_get_contents($this->clis.'/environment');
        self::assertStringNotContainsString('INTAKT_PROBE_SECRET', $environment);
        self::assertStringNotContainsString('INTAKT_PROBE_DOTENV', $environment);
        self::assertStringContainsString($this->clis, $environment);
    }

    public function testTheCheckedCliGetsAnEmptyHomeOfItsOwnThatIsRemovedAfterwards(): void
    {
        // Shell built-ins only, because PATH holds nothing but the fixtures.
        $this->cli('claude', implode("\n", [
            'echo "$HOME" > "${0%/*}/probe-folder"',
            'for entry in "$HOME"/* "$HOME"/.[!.]* "$HOME"/..?*; do if [ -e "$entry" ]; then echo "$entry"; fi; done > "${0%/*}/probe-folder-contents"',
            ': > "$HOME/.written" || exit 9',
            'if [ -e "$HOME/.written" ]; then echo "$HOME/.written" > "${0%/*}/written"; fi',
        ]));

        $tester = $this->execute(Provider::ClaudeCode, [new CliCallSite('judge', CliCallLocation::InProcess)]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        $home = trim((string) file_get_contents($this->clis.'/probe-folder'));
        self::assertNotSame(getenv('HOME'), $home);
        self::assertSame('', file_get_contents($this->clis.'/probe-folder-contents'));
        self::assertSame($home.'/.written', trim((string) file_get_contents($this->clis.'/written')));
        self::assertDirectoryDoesNotExist($home);
    }

    public function testACliEndedBySignalFailsNamingTheSignalAndTheOtherClisAreStillChecked(): void
    {
        $this->cli('claude', 'kill -TERM $$');
        $this->cli('codex', 'echo "codex-cli 0.80.0"');
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('projects')->willReturn(new ProjectNames('alpha'));
        $resolver->method('configured')->willReturnCallback(static fn (string $project, Tier $tier): ResolvedModel => new ResolvedModel(Tier::Light === $tier ? Provider::ClaudeCode : Provider::Codex, 'm'));
        $callSites = self::createStub(CliCallSites::class);
        $callSites->method('of')->willReturn([new CliCallSite('judge', CliCallLocation::InProcess)]);

        $tester = $this->executeWith($resolver, $callSites);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Project "alpha", tier "light": the claude CLI cannot run in Intakt\'s container ("claude --version" ended on signal 15); its callers in Intakt\'s own process: judge.', $this->flat($tester->getErrorOutput()));
        self::assertStringContainsString('the codex CLI runs in Intakt\'s container.', $tester->getDisplay());
    }

    public function testAnInProcessTierWhoseCliRunsPasses(): void
    {
        $this->cli('claude', 'echo "2.1.330 (Claude Code)"');

        $tester = $this->execute(Provider::ClaudeCode, [new CliCallSite('judge', CliCallLocation::InProcess)]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Project "alpha", tier "light": the claude CLI runs in Intakt\'s container.', $tester->getDisplay());
    }

    public function testEveryTierOfEveryProjectIsCheckedButEachCliIsStartedOnce(): void
    {
        $this->cli('claude', 'echo "$*" >> "${0%/*}/calls"');
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('projects')->willReturn(new ProjectNames('alpha', 'beta'));
        $resolver->method('configured')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'm'));
        $callSites = self::createStub(CliCallSites::class);
        $callSites->method('of')->willReturn([new CliCallSite('judge', CliCallLocation::InProcess)]);

        $tester = $this->executeWith($resolver, $callSites);

        self::assertSame(6, substr_count($tester->getDisplay(), 'the claude CLI runs'));
        self::assertSame("--version\n", file_get_contents($this->clis.'/calls'));
    }

    public function testACliThatExitsWithAnErrorFailsWithItsStatus(): void
    {
        $this->cli('codex', 'exit 3');

        $tester = $this->execute(Provider::Codex, [new CliCallSite('sizing', CliCallLocation::InProcess)]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('the codex CLI cannot run in Intakt\'s container ("codex --version" exited with 3); its callers in Intakt\'s own process: sizing.', $this->flat($tester->getErrorOutput()));
    }

    public function testACodexTierUsedOnlyByReviewersInReviewJobsPassesWithoutCodexWhenTheReviewImageHasIt(): void
    {
        $tester = $this->execute(Provider::Codex, [new CliCallSite('reviewer docs', CliCallLocation::ReviewJob)], $this->reviewImageWith('codex'));

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('', $tester->getErrorOutput());
        self::assertStringContainsString('Project "alpha", tier "light": the codex CLI is in the build manifest of the review image.', $tester->getDisplay());
    }

    public function testATierUsedOnlyInReviewJobsWhoseCliTheReviewImageLacksFailsAndNamesTheProjectTierAndCli(): void
    {
        $this->cli('codex', 'echo "codex-cli 0.80.0"');

        $tester = $this->execute(Provider::Codex, [new CliCallSite('reviewer docs', CliCallLocation::ReviewJob), new CliCallSite('reviewer security', CliCallLocation::ReviewJob)], $this->reviewImageWith('claude'));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Project "alpha", tier "light": the codex CLI is not in the build manifest of the review image (no package the review image installs provides it); its callers in review jobs: reviewer docs, reviewer security.', $this->flat($tester->getErrorOutput()));
    }

    public function testAReviewImageWhoseCliListIsUnknownFailsWithTheReason(): void
    {
        $image = self::createStub(ReviewImageClis::class);
        $image->method('includes')->willThrowException(ReviewImageClisUnknown::because(new RuntimeException('the lock is gone')));

        $tester = $this->execute(Provider::Codex, [new CliCallSite('reviewer docs', CliCallLocation::ReviewJob)], $image);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('whether the review image has the codex CLI is unknown (The CLIs of the review image are unknown: the lock is gone); its callers in review jobs: reviewer docs. Repair docker/job/cli/package.json and its package-lock.json', $this->flat($tester->getErrorOutput()));
    }

    public function testATierWithACallerInIntaktsOwnProcessIsCheckedThereAndNotInTheReviewImage(): void
    {
        $this->cli('codex', 'echo "codex-cli 0.80.0"');

        $tester = $this->execute(Provider::Codex, [new CliCallSite('reviewer docs', CliCallLocation::ReviewJob), new CliCallSite('sizing', CliCallLocation::InProcess)], $this->reviewImageWith());

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertStringContainsString('the codex CLI runs in Intakt\'s container.', $tester->getDisplay());
        self::assertStringNotContainsString('review image', $tester->getDisplay());
    }

    public function testAReviewerRefusedForItsEngineDoesNotStopTheStart(): void
    {
        $tester = $this->execute(Provider::ClaudeCode, [new CliCallSite('reviewer docs', CliCallLocation::Refused)]);

        self::assertSame(0, $tester->getStatusCode());
    }

    protected function setUp(): void
    {
        $this->clis = sys_get_temp_dir().'/intakt-startup-clis-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->clis);
        $this->path = getenv('PATH');
        // Only the fixtures, so a CLI installed on the machine running the tests cannot stand in for a missing one.
        putenv('PATH='.$this->clis);
    }

    protected function tearDown(): void
    {
        putenv(false === $this->path ? 'PATH' : 'PATH='.$this->path);
        new Filesystem()->remove($this->clis);
    }

    private function cli(string $name, string $body): void
    {
        new Filesystem()->dumpFile($this->clis.'/'.$name, "#!/bin/sh\n".$body."\n");
        new Filesystem()->chmod($this->clis.'/'.$name, 0o755);
    }

    private function reviewImageWith(string ...$clis): ReviewImageClis
    {
        $image = self::createStub(ReviewImageClis::class);
        $image->method('includes')->willReturnCallback(static fn (string $cli): bool => in_array($cli, $clis, true));

        return $image;
    }

    /**
     * @param list<CliCallSite> $sites
     */
    private function execute(Provider $provider, array $sites, ?ReviewImageClis $image = null): CommandTester
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('projects')->willReturn(new ProjectNames('alpha'));
        $resolver->method('configured')->willReturn(new ResolvedModel($provider, 'm'));
        $callSites = self::createStub(CliCallSites::class);
        $callSites->method('of')->willReturnCallback(static fn (string $project, Tier $tier): array => Tier::Light === $tier ? $sites : []);

        return $this->executeWith($resolver, $callSites, $image);
    }

    private function executeWith(TierResolver $resolver, CliCallSites $callSites, ?ReviewImageClis $image = null): CommandTester
    {
        $application = new Application();
        $application->addCommand(new CheckStartupClisCommand($resolver, $callSites, $image ?? $this->reviewImageWith()));
        $tester = new CommandTester($application->find('intakt:ai:check-startup-clis'));
        $tester->execute([], ['capture_stderr_separately' => true]);

        return $tester;
    }

    // Flattened, because the error block wraps its text at the terminal width.
    private function flat(string $output): string
    {
        return (string) preg_replace('/\s*\n\s*(?:!\s+)?/', ' ', $output);
    }
}
