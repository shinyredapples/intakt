<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Plugin\Forge\Contract\ReviewComment;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\PartIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\GitHubForge\Domain\OtherProjectLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeOpener;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskParts;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The writers as the SQLite test install wires them, over recorded answers of GitHub, so the text each kind of write sends is proven through the container.
#[CoversClass(GitHubChangeOpener::class)]
#[CoversClass(GitHubForge::class)]
#[CoversClass(GitHubIssueComments::class)]
#[CoversClass(GitHubTaskParts::class)]
#[UsesClass(OtherProjectLinks::class)]
final class OutgoingReferencesOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string OPTED_IN = 'For its maintainers: https://github.com/symfony/ai/pull/12 <!-- upstream-link: reply to their review -->';
    private const string WRITTEN = "Same cause as symfony/symfony#68358, see #12 and acme/widget#3.\n".self::OPTED_IN;
    private const string SENT = "Same cause as `symfony/symfony#68358`, see #12 and acme/widget#3.\n".self::OPTED_IN;

    /** @var array<string, mixed> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testAPullRequestDescriptionIsSentWithOnlyTheOptedInLinkLeftPlain(): void
    {
        $this->service('intakt.test.change_opening', ChangeOpening::class)->openOrUpdate(new ProposedChange('widget', 'task', 'main', new ChangeText('Round half up', self::WRITTEN)));

        self::assertSame(['POST /repos/acme/widget/pulls' => self::SENT], $this->sent);
    }

    public function testACommentIsSentWithOnlyTheOptedInLinkLeftPlain(): void
    {
        $this->service('intakt.test.task_comments', TaskComments::class)->postOnce('widget', 7, new KeyedComment(self::WRITTEN, 'sizing-abc'));

        self::assertSame(['POST /repos/acme/widget/issues/7/comments' => self::SENT."\n\n<!-- intakt:once sizing-abc -->"], $this->sent);
    }

    public function testAReviewIsSentWithOnlyTheOptedInLinkLeftPlain(): void
    {
        $head = new CommitId(self::HEAD);
        $change = new Change(new ChangeId('https://github.com/acme/widget/pull/7'), new CommitRange($head, $head), new Diff('', new ChangedFiles()));

        $this->service('intakt.test.forge_writes', ForgeWrites::class)->postReview('widget', $change, new ReviewComment(self::WRITTEN, new ReviewToken('round-7-token-0123456789'), new JobCredentials()));

        self::assertSame(['POST /repos/acme/widget/pulls/7/reviews' => self::SENT."\n\n<!-- intakt-review-token: round-7-token-0123456789 -->"], $this->sent);
    }

    public function testAnIssueIsSentWithOnlyTheOptedInLinkLeftPlain(): void
    {
        $marker = '<!-- intakt:part task-sizing-abc 1 -->';

        $number = $this->service('intakt.test.task_parts', TaskParts::class)->fileOnce('widget', new PartIssue('Read the cart', self::WRITTEN, $marker, new IssueLabels(), new DateTimeImmutable('2026-11-28T12:00:00Z')));

        self::assertSame([42, ['POST /repos/acme/widget/issues' => self::SENT."\n\n".$marker]], [$number, $this->sent]);
    }

    protected function setUp(): void
    {
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            if (array_key_exists($name, $_SERVER)) {
                $this->savedServer[$name] = $_SERVER[$name];
            }
            if (array_key_exists($name, $_ENV)) {
                $this->savedEnv[$name] = $_ENV[$name];
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        parent::tearDown();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $contract
     *
     * @return T
     */
    private function service(string $id, string $contract): object
    {
        self::bootKernel();
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->written($method, $url, $options) ?? $this->read($url) ?? $trust->answer($url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
        $service = $container->get($id);
        self::assertInstanceOf($contract, $service);

        return $service;
    }

    // Echoes the text back as GitHub does, because a comment and a part are confirmed against what GitHub stored.
    /**
     * @param array<mixed> $options
     */
    private function written(string $method, string $url, array $options): ?MockResponse
    {
        $path = new Uri($url)->getPath();
        if ('POST' !== $method || !str_starts_with($path, '/repos/')) {
            return null;
        }

        $payload = (array) json_decode(is_string($options['body'] ?? null) ? $options['body'] : '', true, flags: JSON_THROW_ON_ERROR);
        $this->sent[$method.' '.$path] = $payload['body'] ?? null;
        $moment = '2026-11-25T10:00:00Z';

        return new MockResponse(json_encode(['number' => 42, 'body' => $payload['body'] ?? null, 'user' => ['login' => RecordedTrust::OWN_IDENTITY, 'type' => 'Bot'], 'performed_via_github_app' => ['id' => 12345], 'created_at' => $moment, 'updated_at' => $moment], JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    private function read(string $url): ?MockResponse
    {
        return match (new Uri($url)->getPath()) {
            '/repos/acme/widget/pulls', '/repos/acme/widget/issues', '/repos/acme/widget/issues/7/comments' => new MockResponse('[]'),
            '/repos/acme/widget/pulls/7' => new MockResponse('{"number":7,"head":{"sha":"'.self::HEAD.'"}}'),
            default => null,
        };
    }
}
