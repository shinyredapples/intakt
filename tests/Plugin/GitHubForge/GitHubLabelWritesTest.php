<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubLabelWrites::class)]
final class GitHubLabelWritesTest extends TestCase
{
    /** @var list<string> */
    private array $writes = [];

    public function testARemovalDeletesTheLabelByItsEncodedName(): void
    {
        $this->writesAnswering(200)->remove('/repos/acme/widget/issues/7', 'model:light');

        self::assertSame(['DELETE /repos/acme/widget/issues/7/labels/model%3Alight'], $this->writes);
    }

    public function testALabelAlreadyGoneCountsAsRemoved(): void
    {
        $this->writesAnswering(404)->remove('/repos/acme/widget/issues/7', 'model:light');

        self::assertCount(1, $this->writes);
    }

    public function testARefusedRemovalFailsTheWrite(): void
    {
        $this->expectException(ForgeWriteFailed::class);

        $this->writesAnswering(403)->remove('/repos/acme/widget/issues/7', 'model:light');
    }

    public function testAShownAdditionPassesWhenTheAnswerListsTheLabel(): void
    {
        $this->writesAnswering(200, '[{"name":"intakt"},{"name":"blocker"}]')->addShown('/repos/acme/widget/issues/7', 'blocker');

        self::assertSame(['POST /repos/acme/widget/issues/7/labels'], $this->writes);
    }

    public function testAShownAdditionAnsweredWithoutTheLabelFails(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered the write of the blocker label without that label.'));

        $this->writesAnswering(200, '[{"name":"intakt"}]')->addShown('/repos/acme/widget/issues/7', 'blocker');
    }

    public function testAShownAdditionAnsweredWithoutAListFails(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered a label write without a list of labels.'));

        $this->writesAnswering(200, 'not json')->addShown('/repos/acme/widget/issues/7', 'blocker');
    }

    public function testAShownAdditionAnsweredWithAnObjectNamingTheLabelFails(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered a label write without a list of labels.'));

        $this->writesAnswering(200, '{"result":{"name":"blocker"}}')->addShown('/repos/acme/widget/issues/7', 'blocker');
    }

    public function testAShownAdditionAnsweredWithAMalformedLabelEntryFails(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered a label write without a list of labels.'));

        $this->writesAnswering(200, '[{"name":"blocker"},"intakt"]')->addShown('/repos/acme/widget/issues/7', 'blocker');
    }

    private function writesAnswering(int $status, string $answer = '[]'): GitHubLabelWrites
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $wiring = TrustChecks::wiring(new MockHttpClient(function (string $method, string $url, array $options) use ($identity, $status, $answer): ResponseInterface {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (!str_contains($path, '/issues/7/labels')) {
                return $identity->request($method, $url, $options);
            }
            $this->writes[] = $method.' '.$path;

            return new MockResponse($answer, ['http_code' => $status]);
        }, 'https://api.github.com'));

        return new GitHubLabelWrites($wiring->calls, $wiring->tokens);
    }
}
