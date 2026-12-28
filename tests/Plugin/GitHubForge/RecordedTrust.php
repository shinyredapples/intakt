<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// Apart from RecordedInstallation, because the trust tests also need the App's own answer, a permission answer per account, the author of each pull request and the activity of each head branch.
final class RecordedTrust
{
    public const string WRITER = 'alice';
    public const string TRIAGE = 'mallory';
    public const string READ = 'rita';
    public const string BOT_BY_TYPE = 'ci-machine';
    public const string OWN_IDENTITY = 'acme-intakt[bot]';
    public const string MAINTAINER_SLUG = 'acme-intakt-maintainer';
    public const string MAINTAINER = 'acme-intakt-maintainer[bot]';
    public const string FOREIGN_BOT = 'dependabot[bot]';
    public const string READER_SLUG = 'acme-reader';
    public const string READER = 'acme-reader[bot]';
    public const string APP_WRITER = 'acme-builder[bot]';

    // The App's answer reads `none`, because that is what GitHub really returns for an App's bot account whatever its installation may write (#5102).
    private const array PERMISSIONS = [
        self::APP_WRITER => 'permission_app_writer.json',
        self::WRITER => 'permission_writer.json',
        self::TRIAGE => 'permission_triage.json',
        self::READ => 'permission_reader.json',
        self::BOT_BY_TYPE => 'permission_bot_type.json',
        self::OWN_IDENTITY => 'permission_own_identity.json',
        self::MAINTAINER => 'permission_maintainer.json',
        self::READER => 'permission_bot_read.json',
        'impostor' => 'permission_other_account.json',
        'carol' => 'permission_unknown_level.json',
    ];

    public const string PULL_BY_WRITER = 'https://github.com/acme/widget/pull/1';
    public const string PULL_BY_TRIAGE = 'https://github.com/acme/widget/pull/2';
    public const string PULL_BY_FOREIGN_BOT = 'https://github.com/acme/widget/pull/3';
    public const string PULL_BY_OWN_IDENTITY = 'https://github.com/acme/widget/pull/4';
    public const string PULL_BY_MAINTAINER = 'https://github.com/acme/widget/pull/5';
    public const string PULL_BY_STRANGER = 'https://github.com/acme/widget/pull/6';
    public const string PULL_WITHOUT_AUTHOR = 'https://github.com/acme/widget/pull/7';
    public const string PULL_WITH_EMPTY_AUTHOR = 'https://github.com/acme/widget/pull/8';
    public const string PULL_FROM_FORK = 'https://github.com/acme/widget/pull/9';
    public const string PULL_FROM_DELETED_FORK = 'https://github.com/acme/widget/pull/10';
    public const string PULL_WITHOUT_HEAD_REPO = 'https://github.com/acme/widget/pull/11';
    public const string PULL_BY_APP_WRITER = 'https://github.com/acme/widget/pull/12';
    public const string PULL_BY_APP_READER = 'https://github.com/acme/widget/pull/13';
    public const string PULL_BY_APP_FROM_FORK = 'https://github.com/acme/widget/pull/14';
    public const string PULL_BY_ORGANIZATION = 'https://github.com/acme/widget/pull/15';
    public const string PULL_BY_APP_WITH_MALFORMED_ACTIVITY = 'https://github.com/acme/widget/pull/16';
    public const string PULL_BY_APP_PUSHED_OVER = 'https://github.com/acme/widget/pull/17';
    public const string PULL_BY_APP_OF_ANOTHER_ACCOUNT = 'https://github.com/acme/widget/pull/18';
    public const string PULL_BY_APP_WITHOUT_ACCOUNT = 'https://github.com/acme/widget/pull/19';
    public const string PULL_BY_APP_MERGING_ITS_HEAD = 'https://github.com/acme/widget/pull/20';
    public const string PULL_BY_APP_WHOSE_PUSHER_WAS_DELETED = 'https://github.com/acme/widget/pull/21';
    public const string PULL_BY_APP_AFTER_ITS_HEAD_MOVED = 'https://github.com/acme/widget/pull/22';
    // Apart from the recorded answer, because the watcher admitted this head (alice pushed it) before the App pushed over it, and the answer already reports the App's newer head.
    public const string HEAD_BEFORE_THE_MOVE = '3434343434343434343434343434343434343434';
    public const string PULL_BY_APP_WITH_SCALAR_ACTOR = 'https://github.com/acme/widget/pull/23';
    public const string PULL_BY_APP_WITHOUT_HEAD_BRANCH = 'https://github.com/acme/widget/pull/24';
    public const string PULL_BY_APP_WITH_ACTIVITY_OBJECT = 'https://github.com/acme/widget/pull/25';
    public const string PULL_UNKNOWN = 'https://github.com/acme/widget/pull/99';

    private const array PULLS = [
        1 => 'pull_by_writer.json',
        2 => 'pull_by_triage.json',
        3 => 'pull_by_foreign_bot.json',
        4 => 'pull_by_own_identity.json',
        5 => 'pull_by_maintainer.json',
        6 => 'pull_by_stranger.json',
        7 => 'pull_without_author.json',
        8 => 'pull_with_empty_author.json',
        9 => 'pull_from_fork.json',
        10 => 'pull_from_deleted_fork.json',
        11 => 'pull_without_head_repo.json',
        12 => 'pull_by_app_writer.json',
        13 => 'pull_by_app_reader.json',
        14 => 'pull_by_app_from_fork.json',
        15 => 'pull_by_organization.json',
        16 => 'pull_by_app_with_malformed_activity.json',
        17 => 'pull_by_app_pushed_over.json',
        18 => 'pull_by_app_of_another_account.json',
        19 => 'pull_by_app_without_id.json',
        20 => 'pull_by_app_merging_its_head.json',
        21 => 'pull_by_app_whose_pusher_was_deleted.json',
        22 => 'pull_by_app_after_its_head_moved.json',
        23 => 'pull_by_app_with_scalar_actor.json',
        24 => 'pull_by_app_without_head_branch.json',
        25 => 'pull_by_app_with_activity_object.json',
    ];

    // Keyed by the full ref and listed newest first, because the author trust asks for `refs/heads/<branch>` in GitHub's default order.
    private const array ACTIVITIES = [
        'refs/heads/feat/12-part-one' => 'activity_app_pushed.json',
        'refs/heads/feat/8-part-one' => 'activity_app_pushed_titled.json',
        'refs/heads/feat/4-task' => 'activity_own_identity_created.json',
        'refs/heads/maintainer/5' => 'activity_maintainer_force_pushed.json',
        'refs/heads/feat/13-reader' => 'activity_writer_pushed.json',
        'refs/heads/feat/16-malformed' => 'activity_malformed_actor.json',
        'refs/heads/feat/17-pushed-over' => 'activity_pushed_over.json',
        'refs/heads/feat/18-renamed' => 'activity_other_account_pushed.json',
        'refs/heads/feat/20-merged-in' => 'activity_app_merged_in.json',
        'refs/heads/feat/21-deleted-pusher' => 'activity_deleted_actor.json',
        'refs/heads/feat/22-moved' => 'activity_app_pushed_after_a_writer.json',
        'refs/heads/feat/23-scalar-actor' => 'activity_scalar_actor.json',
        'refs/heads/feat/25-object' => 'activity_object.json',
    ];

    /** @var list<string> */
    public array $requested = [];

    /** @var array<string, string> */
    public array $credentials = [];

    private ?string $branchActivity = null;

    private ?string $olderActivity = null;

    public function __construct(
        private readonly ClockInterface $readerClock,
        private readonly int $tokenStatus = 201,
    ) {
    }

    // Answers for every branch from then on, because one App's pull request is judged after pushes by different accounts; the changed fields are keyed by the entry's place, newest first.
    /**
     * @param array<int, array<string, mixed>> $changed
     */
    public function recordActivity(string $fixture, array $changed = []): void
    {
        $entries = json_decode((string) file_get_contents(__DIR__.'/Fixtures/'.$fixture), true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($entries));
        foreach ($changed as $place => $fields) {
            assert(is_array($entries[$place]));
            $entries[$place] = array_replace($entries[$place], $fields);
        }

        $this->branchActivity = json_encode($entries, JSON_THROW_ON_ERROR);
        $this->olderActivity = null;
    }

    // The first page names the older one in its Link header as GitHub does, so a check that read on would find what the older page holds.
    /**
     * @param list<array<string, mixed>> $newest
     * @param list<array<string, mixed>> $older
     */
    public function recordActivityPages(array $newest, array $older): void
    {
        $this->branchActivity = json_encode($newest, JSON_THROW_ON_ERROR);
        $this->olderActivity = json_encode($older, JSON_THROW_ON_ERROR);
    }

    // Read from the recorded answer, so a test admits the head GitHub reports unless it moves the branch on purpose; a pull request without a recorded head gets any well-formed one, because its trust fails before the head counts.
    public static function headOf(string $pullRequest): CommitId
    {
        $fixture = self::PULLS[(int) substr((string) strrchr($pullRequest, '/'), 1)] ?? null;
        $answer = null === $fixture ? null : json_decode((string) file_get_contents(__DIR__.'/Fixtures/'.$fixture), true, flags: JSON_THROW_ON_ERROR);
        $head = is_array($answer) ? ($answer['head'] ?? null) : null;
        $sha = is_array($head) ? ($head['sha'] ?? null) : null;

        return new CommitId(is_string($sha) ? $sha : str_repeat('0', 40));
    }

    public function client(): MockHttpClient
    {
        return new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->answer($url, $options), 'https://api.github.com');
    }

    /**
     * @param array<mixed> $options
     */
    public function answer(string $url, array $options): ResponseInterface
    {
        $this->requested[] = $url;
        $this->credentials[$url] = $this->bearerOf($options);
        $uri = new Uri($url);
        $path = $uri->getPath();

        return match (true) {
            str_ends_with($path, '/access_tokens') => $this->token(),
            '/app' === $path => $this->fixture('app.json'),
            str_starts_with($path, '/app/installations/') => $this->fixture('installation.json'),
            str_starts_with($path, '/installation/repositories') => $this->fixture('installation_repositories.json'),
            str_starts_with($path, '/repos/acme/widget/pulls/') => $this->pull($path),
            '/repos/acme/widget/activity' === $path => $this->activity((string) $uri->getQuery()),
            default => $this->permission($path),
        };
    }

    /**
     * @param array<mixed> $options
     */
    private function bearerOf(array $options): string
    {
        $normalized = $options['normalized_headers'] ?? null;
        $headers = is_array($normalized) ? ($normalized['authorization'] ?? null) : null;

        return is_array($headers) && is_string($headers[0] ?? null) ? $headers[0] : '';
    }

    private function token(): MockResponse
    {
        if (201 !== $this->tokenStatus) {
            return new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/access_tokens_401.json'), ['http_code' => $this->tokenStatus]);
        }

        return new MockResponse(json_encode(['token' => 'minted-value', 'expires_at' => RecordedTokenExpiry::anHourAfter($this->readerClock)], JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    private function fixture(string $name): MockResponse
    {
        return new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/'.$name));
    }

    private function pull(string $path): MockResponse
    {
        $fixture = self::PULLS[(int) substr($path, strlen('/repos/acme/widget/pulls/'))] ?? null;

        return null === $fixture ? new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/not_found.json'), ['http_code' => 404]) : $this->fixture($fixture);
    }

    private function activity(string $query): MockResponse
    {
        parse_str($query, $parameters);

        if (null !== $this->olderActivity) {
            return isset($parameters['after'])
                ? new MockResponse($this->olderActivity)
                : new MockResponse((string) $this->branchActivity, ['response_headers' => ['Link' => '<https://api.github.com/repos/acme/widget/activity?'.$query.'&after=older>; rel="next"']]);
        }

        if (null !== $this->branchActivity) {
            return new MockResponse($this->branchActivity);
        }

        $ref = $parameters['ref'] ?? null;
        $fixture = is_string($ref) ? (self::ACTIVITIES[$ref] ?? null) : null;

        return null === $fixture ? new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/not_found.json'), ['http_code' => 404]) : $this->fixture($fixture);
    }

    private function permission(string $path): MockResponse
    {
        $matched = preg_match('#^/repos/acme/widget/collaborators/([^/]+)/permission$#', $path, $parts);
        $fixture = 1 === $matched ? (self::PERMISSIONS[strtolower(rawurldecode($parts[1]))] ?? null) : null;

        return null === $fixture ? new MockResponse((string) file_get_contents(__DIR__.'/Fixtures/not_found.json'), ['http_code' => 404]) : $this->fixture($fixture);
    }
}
