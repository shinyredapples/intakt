<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// One folder for everything a journey's task runs against, because removing it then leaves nothing of the run behind.
final readonly class TaskInstall
{
    public const string PROJECT = 'alpha';
    public const int ISSUE = 7;
    public const string ISSUE_TITLE = 'Charge shipping by weight';
    public const string BRANCH = 'intakt/issue-7';
    // Before every run, because a landing refuses a task or a pull request that changed after the hand-over.
    public const string RECORDED_AT = '2026-12-01T09:00:00Z';
    private const string PROJECTS = <<<'YAML'
        projects:
            alpha:
                watch: { repository: '%s', base: main, task: Review the pull request., github: acme/alpha }
                review_job: { image: intakt-job/alpha:review }
                tiers:
                    strong: { provider: claude_code, model: claude-opus-5-5 }
                    standard: { provider: claude_code, model: claude-sonnet-5-5 }
                    light: { provider: claude_code, model: claude-haiku-5-5 }
                build: { tier: standard }
                review:
                    quorum: all
                    reviewers:
                        - { role: correctness, tier: strong, provider: claude_code, prompt: Check that the change does what the task asks., budget: 10 }
                        - { role: security, tier: standard, provider: claude_code, prompt: Look for ways the change weakens a check., budget: 10 }

        YAML;

    public function __construct(public string $folder)
    {
    }

    public static function remoteIn(string $folder): string
    {
        return $folder.'/remote.git';
    }

    public static function signingKeyIn(string $folder): string
    {
        return $folder.'/signing_key';
    }

    public function prepare(): void
    {
        $files = new Filesystem();
        $files->mkdir($this->folder);
        $remote = $this->remote();
        $remote->create();
        $remote->cloneTo($this->folder.'/watched');
        $remote->handBack(self::BRANCH, $this->folder.'/job-output');
        $files->dumpFile($this->folder.'/intakt.yaml', sprintf(self::PROJECTS, $this->folder.'/watched'));
        $this->recordItems($this->recordedTask());
        // Empty, because the fill reads pull requests and CI runs before it claims, and a new task has none.
        $files->dumpFile($this->folder.'/ci-runs.json', '{}');
        $files->dumpFile($this->watcherRecording(), json_encode(['pulls' => [], 'workflow_runs' => []], JSON_THROW_ON_ERROR));
        $files->dumpFile($this->folder.'/app_key.pem', AppKey::generate()->private);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', self::signingKeyIn($this->folder)])->mustRun();
    }

    public function remote(): TaskRemote
    {
        return new TaskRemote(self::remoteIn($this->folder));
    }

    // What GitHub lists once CI of the opened pull request passed, on the commit the build really pushed, because the review and the landing both take only a head whose own CI is green.
    public function passCiOfThePullRequest(): string
    {
        $head = $this->remote()->showPullRequest(self::BRANCH);
        $pull = ['number' => TaskRemote::PULL_REQUEST, 'html_url' => ScriptedForge::PULL_REQUEST, 'title' => TaskRemote::TITLE, 'head' => ['sha' => $head], 'updated_at' => self::RECORDED_AT];
        // Listed among the issues too, as GitHub does, because the reads behind an item's labels take it from there.
        $this->recordItems($this->recordedTask(), ['number' => TaskRemote::PULL_REQUEST, 'title' => TaskRemote::TITLE, 'body' => '', 'labels' => [], 'user' => ['login' => ScriptedGitHub::LOGIN], 'updated_at' => self::RECORDED_AT, 'pull_request' => [], 'head' => ['ref' => self::BRANCH, 'sha' => $head]]);
        $run = ['name' => 'ci', 'event' => 'pull_request', 'head_sha' => $head, 'created_at' => self::RECORDED_AT, 'status' => 'completed', 'conclusion' => 'success'];
        new Filesystem()->dumpFile($this->watcherRecording(), json_encode(['pulls' => [$pull], 'workflow_runs' => [$run]], JSON_THROW_ON_ERROR));

        return $head;
    }

    // For every process of the journey, because the container is built from the project file and reads the rest when a command runs.
    /**
     * @return array<string, string>
     */
    public function variables(): array
    {
        return [
            'INTAKT_CONFIG' => $this->folder.'/intakt.yaml',
            'BUILD_RECORDING' => $this->folder.'/issues.json',
            'REWORK_RECORDING' => $this->folder.'/ci-runs.json',
            'WATCHER_RECORDING' => $this->watcherRecording(),
            'BUILD_JOB_OUTPUT' => $this->folder.'/job-output',
            // Made up per run: the scripted job starts no CLI, so nothing ever reads it.
            'CLAUDE_CODE_OAUTH_TOKEN' => bin2hex(random_bytes(8)),
            'INTAKT_JOURNEY_TASK' => $this->folder,
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            // An address the reader refuses before any request, because a worker that pushes the board also reads the server status.
            'FRANKENPHP_ADMIN_URL' => 'http://admin-api.invalid',
            ...$this->app(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordedTask(): array
    {
        return [
            'number' => self::ISSUE,
            'title' => self::ISSUE_TITLE,
            'body' => 'Charge shipping by the weight of the parcel.',
            'labels' => [['name' => 'intakt']],
            'user' => ['login' => 'maintainer'],
            'updated_at' => self::RECORDED_AT,
        ];
    }

    /**
     * @param array<string, mixed> ...$items
     */
    private function recordItems(array ...$items): void
    {
        new Filesystem()->dumpFile($this->folder.'/issues.json', json_encode($items, JSON_THROW_ON_ERROR));
    }

    private function watcherRecording(): string
    {
        return $this->folder.'/pull-requests.json';
    }

    // An App of the journey's own, because Intakt publishes a verdict and lands a pull request only as its configured App.
    /**
     * @return array<string, string>
     */
    private function app(): array
    {
        $permissions = ScriptedGitHub::PERMISSIONS;

        return [
            'GITHUB_APP_ID' => ScriptedGitHub::APP_ID,
            'GITHUB_APP_INSTALLATION_ID' => ScriptedGitHub::INSTALLATION_ID,
            'GITHUB_APP_PRIVATE_KEY' => (string) file_get_contents($this->folder.'/app_key.pem'),
            'GITHUB_APP_PERMISSIONS' => implode(',', array_map(static fn (string $name, string $level): string => $name.':'.$level, array_keys($permissions), $permissions)),
            'GITHUB_APP_REPOSITORIES' => ScriptedGitHub::REPOSITORY,
        ];
    }
}
