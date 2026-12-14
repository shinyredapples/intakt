<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor\UseCase;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\JobRoute;
use Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis\CheckTierClisCommand;
use Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis\InProcessCaller;
use Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis\InProcessTierCalls;
use Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis\LocalClis;
use Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis\LocalTierCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CheckTierClisCommand::class)]
#[CoversClass(InProcessTierCalls::class)]
#[CoversClass(LocalClis::class)]
#[CoversClass(LocalTierCall::class)]
#[UsesClass(InProcessCaller::class)]
#[UsesClass(ContainerEngine::class)]
#[UsesClass(JobRoute::class)]
#[UsesClass(Provider::class)]
final class CheckTierClisCommandTest extends TestCase
{
    private const string PROJECT = 'shop';

    private string $directory;

    private string $path;

    public function testAJudgeTierOnAMissingCliStopsBootNamingTheProjectTierAndCli(): void
    {
        $tester = $this->checked($this->tiers(light: 'codex'), [], 'docker');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Project "shop" maps tier "light" to provider "codex", which the judge calls in Intakt\'s own process, but the "codex" CLI cannot run there', $this->flat($tester));
    }

    public function testACodexTierOnlyReviewersUseBootsWhenReviewsRunInJobs(): void
    {
        $this->cli('codex', 'exit 1');

        $tester = $this->checked($this->tiers(standard: 'codex'), $this->panel([$this->reviewer('standard', 'codex')]), 'docker');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertFileDoesNotExist($this->directory.'/codex.ran');
    }

    public function testTheSameReviewerTierStopsBootWithoutAContainerEngine(): void
    {
        $tester = $this->checked($this->tiers(standard: 'codex'), $this->panel([$this->reviewer('standard', 'codex')]), null);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('maps tier "standard" to provider "codex", which a Code reviewer calls', $this->flat($tester));
    }

    public function testAClaudeCodeJudgeTierBootsOnceItsCliRuns(): void
    {
        $this->cli('claude', 'echo 2.1.337');

        $tester = $this->checked($this->tiers(light: 'claude_code'), [], 'docker');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('"claude" runs', $tester->getDisplay());
        self::assertSame("--version\n", file_get_contents($this->directory.'/claude.ran'));
    }

    public function testACliThatIsThereButCannotRunStopsBoot(): void
    {
        $this->cli('claude', 'exit 127');

        $tester = $this->checked($this->tiers(light: 'claude_code'), [], 'docker');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('the "claude" CLI cannot run there', $this->flat($tester));
    }

    public function testASubstituteOfTheJudgeTierOnAMissingCliStopsBoot(): void
    {
        $tiers = $this->tiers();
        $tiers['light']['substitutes'] = [['provider' => 'codex']];

        $tester = $this->checked($tiers, [], 'docker');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('maps tier "light" to provider "codex", which the judge calls', $this->flat($tester));
    }

    public function testAnEscalationTierOnAMissingCliStopsBoot(): void
    {
        $tester = $this->checked($this->tiers(strong: 'codex'), [], 'docker');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('maps tier "strong" to provider "codex", which the escalation review calls', $this->flat($tester));
    }

    /**
     * @param array<string, mixed> $panel
     */
    #[DataProvider('reviewersBesideTheCorePanel')]
    public function testAReviewerBesideTheCorePanelIsCheckedWithoutAContainerEngine(array $panel): void
    {
        $tester = $this->checked($this->tiers(standard: 'codex'), [self::PROJECT => $panel], null);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('maps tier "standard" to provider "codex", which a Code reviewer calls', $this->flat($tester));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function reviewersBesideTheCorePanel(): iterable
    {
        $core = ['tier' => 'strong', 'provider' => 'anthropic'];
        $codex = ['tier' => 'standard', 'provider' => 'codex'];

        yield 'a reviewer a rule adds' => [['reviewers' => [$core], 'rules' => [['reviewers' => [$codex]]]]];
        yield 'the technical writer' => [['reviewers' => [$core], 'rules' => [], 'technical_writer' => $codex]];
    }

    public function testATierALabelCanMoveAReviewerToIsCheckedWithoutAContainerEngine(): void
    {
        $tiers = $this->tiers();
        $tiers['standard']['substitutes'] = [['provider' => 'codex']];

        $tester = $this->checked($tiers, $this->panel([$this->reviewer('strong', 'anthropic')]), null);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('maps tier "standard" to provider "codex", which a Code reviewer calls', $this->flat($tester));
    }

    public function testTiersOnlyOnApiProvidersBootWithoutRunningAnyCli(): void
    {
        $tester = $this->checked($this->tiers(), $this->panel([$this->reviewer('standard', 'anthropic')]), null);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('no tier calls a CLI here', $tester->getDisplay());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-tier-clis-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory.'/bin');
        $this->path = (string) getenv('PATH');
        // Only the test's own folder, so a claude or codex installed on the machine running the tests is never found.
        putenv('PATH='.$this->directory.'/bin');
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        new Filesystem()->remove($this->directory);
    }

    /**
     * @return array{strong: array{provider: string, substitutes: list<array{provider: string}>}, standard: array{provider: string, substitutes: list<array{provider: string}>}, light: array{provider: string, substitutes: list<array{provider: string}>}}
     */
    private function tiers(string $strong = 'anthropic', string $standard = 'anthropic', string $light = 'anthropic'): array
    {
        return [
            'strong' => ['provider' => $strong, 'substitutes' => []],
            'standard' => ['provider' => $standard, 'substitutes' => []],
            'light' => ['provider' => $light, 'substitutes' => []],
        ];
    }

    /**
     * @param array<string, array{provider: string, substitutes: list<array{provider: string}>}> $tiers
     * @param array<string, mixed>                                                               $panels
     */
    private function checked(array $tiers, array $panels, ?string $engine): CommandTester
    {
        /** @var array<string, array{reviewers: list<array{tier: string, provider: string}>}> $panels */
        $calls = new InProcessTierCalls([self::PROJECT => ['tiers' => $tiers]], $panels, new ContainerEngine($engine));
        $application = new Application();
        $application->addCommand(new CheckTierClisCommand($calls, new LocalClis()));
        $tester = new CommandTester($application->find('intakt:vendor:check-clis'));
        $tester->execute([]);

        return $tester;
    }

    // The error block wraps long lines, so the message is read with its line breaks and padding folded.
    private function flat(CommandTester $tester): string
    {
        return (string) preg_replace('/\s*\n\s*(?:\[ERROR\]\s*)?/', ' ', $tester->getDisplay());
    }

    private function cli(string $name, string $then): void
    {
        $file = $this->directory.'/bin/'.$name;
        new Filesystem()->dumpFile($file, sprintf("#!/bin/sh\necho \"\$@\" >> '%s/%s.ran'\n%s\n", $this->directory, $name, $then));
        chmod($file, 0o755);
    }

    /**
     * @return array{tier: string, provider: string}
     */
    private function reviewer(string $tier, string $provider): array
    {
        return ['tier' => $tier, 'provider' => $provider];
    }

    /**
     * @param list<array{tier: string, provider: string}> $reviewers
     *
     * @return array<string, array{reviewers: list<array{tier: string, provider: string}>, rules: list<never>}>
     */
    private function panel(array $reviewers): array
    {
        return [self::PROJECT => ['reviewers' => $reviewers, 'rules' => []]];
    }
}
