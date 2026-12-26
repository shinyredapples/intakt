<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewComment;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Plugin\GitHubForge\Domain\OwnerDecision;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskComments;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnerOnlyWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The writers as an install wires them, on the tables the migrations build and over recorded answers of GitHub, so no wiring of a writer goes around the refusal.
#[Group('persistence')]
#[CoversClass(GitHubForge::class)]
#[CoversClass(GitHubTaskComments::class)]
#[CoversClass(GitHubCalls::class)]
#[CoversClass(OwnerOnlyWrites::class)]
#[UsesClass(OwnerDecision::class)]
final class OwnerDecisionWritesOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string TOKEN = 'round-7-token-0123456789';
    private const string REFUSED = 'The text is an owner\'s decision on a head (approve or changes with its commit id), which only the owner\'s own account writes, so Intakt does not post it.';

    /** @var list<array{string, array<mixed>}> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    #[TestWith(['approve'])]
    #[TestWith(['changes'])]
    public function testAnOwnersDecisionIsWrittenByNoWriterOfTheInstall(string $command): void
    {
        $decision = $command.' '.self::HEAD;
        $forge = $this->service('intakt.test.forge_writes', ForgeWrites::class);
        $comments = $this->service('intakt.test.task_comments', TaskComments::class);

        $refusals = [
            'review' => $this->refusalOf(fn () => $forge->postReview('widget', $this->change(), $this->outcome($decision))),
            'verdict comment' => $this->refusalOf(fn () => $forge->publishVerdict('widget', new ChangeId(self::PULL), $this->verdict($decision))),
            'owner ask' => $this->refusalOf(fn () => $forge->publishVerdict('widget', new ChangeId(self::PULL), $this->verdict('The verdict.', 'Ask, part 1.', $decision))),
            'task comment' => $this->refusalOf(static fn () => $comments->postOnce('widget', 7, new KeyedComment($decision, 'sizing-abc'))),
        ];

        self::assertSame(array_fill_keys(['review', 'verdict comment', 'owner ask', 'task comment'], self::REFUSED), $refusals);
        self::assertSame([], $this->sent);
        self::assertSame(0, $this->ownerLinesInTheLedger());
    }

    public function testARoundThatApprovesIsPostedAsOneReviewOfTheCommentKind(): void
    {
        $this->service('intakt.test.forge_writes', ForgeWrites::class)->postReview('widget', $this->change(), $this->outcome('Two reviewers approve.'));

        self::assertSame([['POST /repos/acme/widget/pulls/7/reviews', [
            'commit_id' => self::HEAD,
            'event' => 'COMMENT',
            'body' => "Two reviewers approve.\n\n<!-- intakt-review-token: ".self::TOKEN.' -->',
        ]]], $this->sent);
        self::assertSame(0, $this->ownerLinesInTheLedger());
    }

    #[Override]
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

        self::bootKernel();
        $this->migrateAnEmptyDatabase();
        $this->recordGitHub();
    }

    #[Override]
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
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($contract, $service);

        return $service;
    }

    private function change(): Change
    {
        $head = new CommitId(self::HEAD);

        return new Change(new ChangeId(self::PULL), new CommitRange($head, $head), new Diff('', new ChangedFiles()));
    }

    private function outcome(string $text): ReviewComment
    {
        return new ReviewComment($text, new ReviewToken(self::TOKEN), new JobCredentials());
    }

    private function refusalOf(Closure $write): string
    {
        try {
            $write();
        } catch (ForgeWriteFailed $refused) {
            return $refused->getMessage();
        }

        return 'sent';
    }

    private function verdict(string $comment, string ...$asks): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', $comment, new ReviewToken(self::TOKEN), new CommentBodies(...$asks));
    }

    private function ownerLinesInTheLedger(): int
    {
        $count = self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne("SELECT COUNT(*) FROM ledger_event WHERE kind LIKE 'owner_%'");

        return is_numeric($count) ? (int) $count : self::fail('The ledger could not be counted.');
    }

    private function migrateAnEmptyDatabase(): void
    {
        EmptyDatabase::in(self::getContainer());
        $application = new Application(self::$kernel ?? self::fail('The kernel is booted before the migrations.'));
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        // Closed, because MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open.
        self::getContainer()->get('doctrine.dbal.default_connection')->close();
    }

    private function recordGitHub(): void
    {
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->written($method, $url, $options) ?? $this->read($url) ?? $trust->answer($url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
    }

    /**
     * @param array<mixed> $options
     */
    private function written(string $method, string $url, array $options): ?MockResponse
    {
        $path = new Uri($url)->getPath();
        if ('GET' === $method || !str_starts_with($path, '/repos/')) {
            return null;
        }

        $this->sent[] = [$method.' '.$path, (array) json_decode(is_string($options['body'] ?? null) ? $options['body'] : '', true, flags: JSON_THROW_ON_ERROR)];

        return new MockResponse('{}', ['http_code' => 201]);
    }

    private function read(string $url): ?MockResponse
    {
        return match (new Uri($url)->getPath()) {
            '/repos/acme/widget/issues/7/comments' => new MockResponse('[]'),
            '/repos/acme/widget/pulls/7' => new MockResponse('{"number":7,"state":"open","merged":false,"head":{"sha":"'.self::HEAD.'"}}'),
            default => null,
        };
    }
}
