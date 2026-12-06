<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubTaskLabels::class)]
#[UsesClass(GitHubLabelWrites::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(RepositoryAddress::class)]
final class GitHubTaskLabelsTest extends TestCase
{
    /** @var list<string> */
    private array $writes = [];

    private ?MockHttpClient $identity = null;

    public function testALabelIsAddedToTheIssueOfTheProjectsRepository(): void
    {
        $this->labels()->add('alpha', 7, 'intakt:needs-you');

        self::assertSame(['POST /repos/acme/widget/issues/7/labels'], $this->writes);
    }

    public function testAProjectWithoutARepositoryWritesNothing(): void
    {
        $this->expectException(ForgeWriteFailed::class);

        try {
            $this->labels()->add('beta', 7, 'intakt:needs-you');
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    public function testAnIssueNumberBelowOneWritesNothing(): void
    {
        $this->expectException(ForgeWriteFailed::class);

        try {
            $this->labels()->add('alpha', 0, 'intakt:needs-you');
        } finally {
            self::assertSame([], $this->writes);
        }
    }

    private function labels(): GitHubTaskLabels
    {
        $this->identity = new RecordedTrust(TrustChecks::clock())->client();
        $wiring = TrustChecks::wiring(new MockHttpClient($this->answer(...), 'https://api.github.com'));

        return new GitHubTaskLabels(new GitHubLabelWrites($wiring->calls, $wiring->tokens), new WatchedRepositories(['alpha' => ['github' => 'acme/widget']]));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_contains($path, '/labels')) {
            $this->writes[] = $method.' '.$path;

            return new MockResponse('[]', ['http_code' => 200]);
        }

        return ($this->identity ?? throw new LogicException('No identity client.'))->request($method, $url, $options);
    }
}
