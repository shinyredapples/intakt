<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;

#[CoversClass(ScriptedGitHub::class)]
#[CoversClass(TaskForge::class)]
#[CoversClass(DemoRemote::class)]
final class ScriptedGitHubTest extends TestCase
{
    private const string PULLS = 'https://api.github.com/repos/acme/alpha/pulls';

    private TemporaryRepository $sample;

    private TaskForge $forge;

    private MockHttpClient $github;

    public function testAPullRequestOfAPushedBranchIsOpenedAndThenListed(): void
    {
        $before = $this->github->request('GET', self::PULLS)->toArray();
        $status = $this->github->request('POST', self::PULLS, ['json' => ['title' => 'Add it', 'base' => 'main', 'head' => 'main']])->getStatusCode();
        $listed = $this->github->request('GET', self::PULLS)->toArray();

        self::assertSame([[], 201], [$before, $status]);
        self::assertSame([['ref' => 'main', 'sha' => $this->forge->headOf('main')]], array_column($listed, 'head'));
    }

    public function testAPullRequestOfABranchNobodyPushedIsRefused(): void
    {
        $status = $this->github->request('POST', self::PULLS, ['json' => ['title' => 'Add it', 'base' => 'main', 'head' => 'intakt/issue-1']])->getStatusCode();

        self::assertSame([422, null], [$status, $this->forge->pullRequest()]);
    }

    public function testAnotherHostReadsAsUnreachable(): void
    {
        $this->expectException(TransportException::class);

        $this->github->request('GET', 'http://localhost:2019/metrics');
    }

    public function testAGitHubRequestNobodyScriptedFailsByItsName(): void
    {
        try {
            $this->github->request('DELETE', self::PULLS);
            self::fail('The request nobody scripted was answered.');
        } catch (LogicException $unscripted) {
            self::assertSame('The scripted forge has no answer to DELETE /repos/acme/alpha/pulls', $unscripted->getMessage());
        }
    }

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir().'/intakt-task-forge-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($directory);
        $this->sample = new TemporaryRepository();
        $this->sample->commitFile('a.txt', 'one');
        $this->forge = new TaskForge($directory);
        new DemoRemote($this->forge)->createFrom($this->sample->path);
        $this->github = new MockHttpClient(new ScriptedGitHub($this->forge, new MockClock()));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->forge->directory);
        $this->sample->remove();
    }
}
