<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(InstallCheck::class)]
#[CoversClass(InstallProcessRunner::class)]
#[CoversClass(InstallWalk::class)]
#[UsesClass(InstallCheckAlarm::class)]
#[UsesClass(InstallReport::class)]
#[UsesClass(InstallStepResult::class)]
#[UsesClass(ReadmeInstallBlock::class)]
#[UsesClass(GitHubIssues::class)]
final class InstallCheckCommandTest extends TestCase
{
    private const string CHECKOUT = __DIR__.'/../../..';
    private const string README = "<!-- install-check -->\n```\ngit clone https://github.com/shinyredapples/intakt.git && cd intakt\n%s\n```\n";
    // It rewrites the README's address the way git's url.<base>.insteadOf does, so the test proves the rewrite reaches git without a network.
    private const string FAKE_GIT = <<<'PHP'
        <?php
        if (false !== getenv('OPENAI_API_KEY') || false !== getenv('GH_TOKEN')) { touch(__DIR__.'/leaked'); }
        $arguments = array_values(array_filter(array_slice($argv, 2), static fn (string $argument): bool => '--' !== $argument));
        $from = $arguments[0];
        for ($i = 0; $i < (int) getenv('GIT_CONFIG_COUNT'); ++$i) {
            if (getenv('GIT_CONFIG_VALUE_'.$i) === $from) { $from = substr((string) getenv('GIT_CONFIG_KEY_'.$i), 4, -10); }
        }
        if (!is_file($from.'/README.md')) { fwrite(STDERR, "fatal: repository '$from' not found\n"); exit(128); }
        $to = $arguments[1] ?? basename($arguments[0], '.git');
        mkdir($to, 0777, true);
        copy($from.'/README.md', $to.'/README.md');
        PHP;
    private const string FAKE_DOCKER = <<<'PHP'
        <?php
        if (false !== getenv('OPENAI_API_KEY') || false !== getenv('GH_TOKEN')) { touch(__DIR__.'/leaked'); }
        if ('compose' !== $argv[1]) { fwrite(STDERR, "docker: unknown command: docker {$argv[1]}\n"); exit(1); }
        PHP;
    private const string FAKE_NODE = <<<'PHP'
        <?php
        if (false !== getenv('OPENAI_API_KEY') || false !== getenv('GH_TOKEN')) { touch(__DIR__.'/leaked'); }
        PHP;
    private const string FAKE_GH = <<<'PHP'
        <?php
        $arguments = array_slice($argv, 1);
        $input = in_array('--body-file', $arguments, true) ? stream_get_contents(STDIN) : '';
        file_put_contents(__DIR__.'/gh-calls.jsonl', json_encode(['arguments' => $arguments, 'input' => $input])."\n", FILE_APPEND);
        echo ['api', 'user'] === array_slice($arguments, 0, 2) ? 'alarm[bot]' : ('api' === $arguments[0] ? '[[]]' :('create' === $arguments[1] ? 'https://github.com/example/repo/issues/7' : ''));
        PHP;

    private string $directory = '';

    private string $key = '';

    public function testABrokenReadmeCommandFailsItsStepExitsOneAndFilesItsIssueThroughJourneyAlarm(): void
    {
        $run = $this->installCheck('docker compsoe up -d --wait', ['GITHUB_REPOSITORY' => 'example/repo', 'GH_TOKEN' => 'stand-in-'.bin2hex(random_bytes(8))]);

        self::assertSame(1, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertStringContainsString("passed  install: git clone https://github.com/shinyredapples/intakt.git && cd intakt\n", $run->getOutput());
        self::assertStringContainsString("failed  install: docker compsoe up -d --wait\n    docker: unknown command: docker compsoe\n", $run->getOutput());
        self::assertStringContainsString('filed https://github.com/example/repo/issues/7', $run->getOutput());
        self::assertStringContainsString('docker: unknown command: docker compsoe', (string) file_get_contents($this->directory.'/gh-calls.jsonl'));
        self::assertFileDoesNotExist($this->directory.'/leaked');
        self::assertStringNotContainsString($this->key, $run->getOutput().$run->getErrorOutput());
    }

    public function testAWorkingReadmePassesEveryStepAndARunByHandOnlyPrints(): void
    {
        $run = $this->installCheck('docker compose up -d --wait', []);

        self::assertSame(0, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertStringContainsString("passed  teardown: stop the containers and remove their volume\n", $run->getOutput());
        self::assertStringContainsString('not reported: set GITHUB_REPOSITORY', $run->getOutput());
        self::assertFileDoesNotExist($this->directory.'/gh-calls.jsonl');
        self::assertFileDoesNotExist($this->directory.'/leaked');
    }

    public function testARepositoryThatCannotBeClonedExitsTwoAndFilesItsOneFailedCouldNotRunStep(): void
    {
        $run = $this->installCheck(null, ['GITHUB_REPOSITORY' => 'example/repo', 'GH_TOKEN' => 'stand-in-'.bin2hex(random_bytes(8))]);
        $steps = InstallReport::fromJson((string) file_get_contents($this->directory.'/report.json'))->steps;

        self::assertSame(2, $run->getExitCode());
        self::assertEquals([new InstallStepResult(InstallReport::COULD_NOT_RUN, InstallStatus::Failed, $steps[0]->tail)], $steps);
        self::assertSame('the install check could not run: '.$steps[0]->tail."\n", $run->getErrorOutput());
        self::assertStringStartsWith('git clone failed: ', $steps[0]->tail);
        self::assertStringContainsString('filed https://github.com/example/repo/issues/7', $run->getOutput());
        self::assertSame([], glob($this->directory.'/intakt-install-check-*'));
    }

    public function testACloneThatPrintsInvalidUtf8ExitsTwoAndStillWritesItsReport(): void
    {
        $this->cloneFailsWith("clone failed: \xff");

        $run = $this->installCheck(null, []);

        self::assertSame(2, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
        self::assertSame("git clone failed: clone failed: \u{FFFD}", InstallReport::fromJson((string) file_get_contents($this->directory.'/report.json'))->steps[0]->tail);
    }

    public function testACloneFailureThatEchoesATokenInItsAddressKeepsTheTokenOutOfTheReportAndTheOutput(): void
    {
        $token = 'stand-in-'.bin2hex(random_bytes(8));
        $this->cloneFailsWith("fatal: unable to access 'https://example.invalid/repo?token=".$token."/': URL rejected");

        $run = $this->installCheck(null, []);

        self::assertSame(2, $run->getExitCode());
        self::assertStringNotContainsString($token, file_get_contents($this->directory.'/report.json').$run->getOutput().$run->getErrorOutput());
        self::assertSame("git clone failed: fatal: unable to access 'https://example.invalid/repo?[redacted]", InstallReport::fromJson((string) file_get_contents($this->directory.'/report.json'))->steps[0]->tail);
    }

    public function testACloneFailureThatEchoesAQueryWithASpaceKeepsAllOfItOutOfTheReportAndTheOutput(): void
    {
        $token = 'stand-in-'.bin2hex(random_bytes(8));
        $this->cloneFailsWith("fatal: unable to access 'https://example.invalid:99999/repo?token=prefix ".$token."/': URL rejected");

        $run = $this->installCheck(null, []);

        self::assertSame(2, $run->getExitCode());
        self::assertStringNotContainsString($token, file_get_contents($this->directory.'/report.json').$run->getOutput().$run->getErrorOutput());
    }

    #[DataProvider('addressesWithAQuoteOrAnAtInACredential')]
    public function testACloneFailureThatEchoesAQuoteOrAnAtInsideACredentialKeepsAllOfItOutOfTheReportAndTheOutput(string $before, string $after): void
    {
        $token = 'stand-in-'.bin2hex(random_bytes(8));
        $this->cloneFailsWith("fatal: unable to access '".$before.$token.$after."/': URL rejected");

        $run = $this->installCheck(null, []);

        self::assertSame(2, $run->getExitCode());
        self::assertStringNotContainsString($token, file_get_contents($this->directory.'/report.json').$run->getOutput().$run->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addressesWithAQuoteOrAnAtInACredential(): iterable
    {
        yield 'an apostrophe in a query' => ["https://example.invalid:99999/repo?token=prefix'", ''];
        yield 'a double quote in a query' => ['https://example.invalid:99999/repo?token=prefix"', ''];
        yield 'an apostrophe in a password' => ["https://user:prefix'", '@example.invalid/repo'];
        yield 'a double quote in a password' => ['https://user:prefix"', '@example.invalid/repo'];
        yield 'an @ in the query of an address without a path' => ['https://example.invalid:99999?token=prefix@', ''];
    }

    public function testAGitThatEchoesThePartOfAQueryAfterAnAtAsTheHostKeepsItOutOfTheReportAndTheOutput(): void
    {
        $token = 'stand-in-'.bin2hex(random_bytes(8));
        $this->cloneFailsWith("fatal: unable to access 'https://".$token."/': URL rejected: Port number was not a decimal number between 0 and 65535");

        $run = $this->installCheck(null, [], 'https://example.invalid:99999?token=prefix@'.$token);

        self::assertSame(2, $run->getExitCode());
        self::assertStringNotContainsString($token, file_get_contents($this->directory.'/report.json').$run->getOutput().$run->getErrorOutput());
        self::assertSame("git clone failed: fatal: unable to access 'https://[redacted]/': URL rejected: Port number was not a decimal number between 0 and 65535", InstallReport::fromJson((string) file_get_contents($this->directory.'/report.json'))->steps[0]->tail);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-install-check-command-'.bin2hex(random_bytes(6));
        $this->key = 'stand-in-'.bin2hex(random_bytes(8));
        $files = new Filesystem();

        foreach (['git' => self::FAKE_GIT, 'docker' => self::FAKE_DOCKER, 'node' => self::FAKE_NODE, 'gh' => self::FAKE_GH] as $name => $script) {
            $files->dumpFile($this->directory.'/'.$name, '#!'.PHP_BINARY."\n".$script);
            $files->chmod($this->directory.'/'.$name, 0o755);
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    // Its raw bytes reach the check exactly as a real git's stderr would.
    private function cloneFailsWith(string $message): void
    {
        new Filesystem()->dumpFile($this->directory.'/git', '#!'.PHP_BINARY."\n<?php\nfwrite(STDERR, base64_decode('".base64_encode($message."\n")."'));\nexit(128);\n");
        new Filesystem()->chmod($this->directory.'/git', 0o755);
    }

    /**
     * @param array<string, string> $environment
     */
    private function installCheck(?string $command, array $environment, ?string $repository = null): Process
    {
        // Without a command no README is written, so the fake git cannot clone the repository.
        if (null !== $command) {
            new Filesystem()->dumpFile($this->directory.'/repository/README.md', sprintf(self::README, $command));
        }

        $run = new Process([PHP_BINARY, self::CHECKOUT.'/bin/install-check', $repository ?? $this->directory.'/repository'], self::CHECKOUT, [
            'PATH' => $this->directory.':'.getenv('PATH'),
            'TMPDIR' => $this->directory,
            'OPENAI_API_KEY' => $this->key,
            'ANTHROPIC_API_KEY' => false,
            'GH_TOKEN' => false,
            'GITHUB_TOKEN' => false,
            'GITHUB_REPOSITORY' => false,
            'GITHUB_RUN_ID' => false,
            ...$environment,
        ], null, 60);
        $run->run();

        if (1 === preg_match('/^logs and screenshots in (var\/install-check\/\S+)$/m', $run->getOutput(), $logs)) {
            // The checkout is kept clean, so the report moves beside the fakes for the test to read.
            new Filesystem()->copy(self::CHECKOUT.'/'.$logs[1].'/report.json', $this->directory.'/report.json');
            new Filesystem()->remove(self::CHECKOUT.'/'.$logs[1]);
        }

        return $run;
    }
}
