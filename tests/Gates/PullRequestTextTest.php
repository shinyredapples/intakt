<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\OtherProjectReferences;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class PullRequestTextTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../.github/ci/pull-request-text.php';
    private const string WORKFLOW = __DIR__.'/../../.github/workflows/pull-request-text.yml';

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function texts(): iterable
    {
        yield 'a plain reference in the description' => ['Fix rounding', "Line one\nsymfony/ai#12", 1];
        yield 'a plain reference in the title' => ['Fix symfony/ai#12', 'Clean', 1];
        yield 'a plain commit address' => ['Fix', 'see github.com/symfony/ai/commit/abcdef1', 1];
        yield 'a backticked reference' => ['Fix rounding', '`symfony/ai#12`', 0];
        yield 'a backticked address' => ['Fix rounding', '`https://github.com/symfony/ai/pull/12`', 0];
        yield 'an opt-in with a reason' => ['Fix', 'symfony/ai#12 <!-- upstream-link: reply for maintainers -->', 0];
        yield 'an opt-in without a reason' => ['Fix', 'symfony/ai#12 <!-- upstream-link: -->', 1];
        yield 'this repository in any letter case' => ['Fix', 'ShinyRedApples/Intakt#5', 0];
        yield 'a null description' => ['Fix rounding', '', 0];
    }

    #[DataProvider('texts')]
    public function testItFailsOnlyAPlainReferenceToAnotherProject(string $title, string $body, int $exit): void
    {
        $result = $this->check(['pull_request' => ['title' => $title, 'body' => '' === $body ? null : $body]]);

        self::assertSame($exit, $result[0]);
        self::assertSame(0 === $exit, '' === $result[1]);
    }

    public function testItNamesTheFieldAndLineWithoutTheRestOfAnAddress(): void
    {
        $result = $this->check(['pull_request' => ['title' => 'Fix', 'body' => "ok\nhttps://github.com/symfony/ai/pull/12?token=secret"]]);

        self::assertSame(1, $result[0]);
        self::assertStringContainsString('description line 2: github.com/symfony/ai/pull/12 links another project', $result[1]);
        self::assertStringNotContainsString('secret', $result[1]);
    }

    public function testAReferenceRightAfterAnAddressGetsTheSharedMessageWithoutTheAddress(): void
    {
        $result = $this->check(['pull_request' => ['title' => 'Fix', 'body' => 'see https://localhost/?q=secret))&token=private/repo@deadbeef']]);

        self::assertSame(1, $result[0]);
        self::assertSame('description line 1: '.new OtherProjectReferences()->message(OtherProjectReferences::AFTER_AN_ADDRESS)."\n", $result[1]);
        self::assertStringContainsString('a reference right after an address may link another project; put the address in backticks', $result[1]);
        self::assertStringNotContainsString('localhost', $result[1]);
        self::assertStringNotContainsString('private', $result[1]);
        self::assertStringNotContainsString('secret', $result[1]);
    }

    public function testItFailsOnAnEventWithoutAPullRequestWithoutPrintingIt(): void
    {
        $result = $this->check(['issue' => ['title' => 'symfony/ai#12']]);

        self::assertSame(1, $result[0]);
        self::assertStringNotContainsString('symfony', $result[1]);
    }

    public function testEditingTheTextRunsTheSameCheckOnTheRepositorysOwnPullRequests(): void
    {
        $source = (string) file_get_contents(self::WORKFLOW);
        /** @var array{on: array<string, array{types: list<string>}>, permissions: array<string, string>, jobs: array{text: array{if: string}}} $workflow */
        $workflow = Yaml::parse($source);

        self::assertSame(['opened', 'reopened', 'synchronize', 'edited'], $workflow['on']['pull_request']['types']);
        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        self::assertStringContainsString('persist-credentials: false', $source);
        self::assertStringContainsString('php /workspace/.github/ci/pull-request-text.php /event.json', $source);
        self::assertSame(['pull_request'], array_keys($workflow['on']));
        self::assertStringStartsWith('github.event.pull_request.head.repo.full_name == github.repository && ', $workflow['jobs']['text']['if']);
    }

    // Because Dependabot fills its descriptions with release notes that link the updated project, each of its pull requests would fail.
    public function testDependabotsPullRequestsAreNotChecked(): void
    {
        self::assertStringContainsString("github.event.pull_request.user.login != 'dependabot[bot]'", (string) file_get_contents(self::WORKFLOW));
    }

    public function testThePullRequestTextNeverReachesAShellOrTheNetwork(): void
    {
        $source = (string) file_get_contents(self::WORKFLOW);

        self::assertStringNotContainsString('pull_request.title', $source);
        self::assertStringNotContainsString('pull_request.body', $source);
        self::assertStringNotContainsString('secrets.', $source);
        self::assertStringContainsString('--network none', $source);
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array{int, string}
     */
    private function check(array $event): array
    {
        $file = tempnam(sys_get_temp_dir(), 'event');
        file_put_contents($file, json_encode($event, JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, self::SCRIPT, $file]);
        $process->run();
        unlink($file);

        return [(int) $process->getExitCode(), $process->getErrorOutput()];
    }
}
