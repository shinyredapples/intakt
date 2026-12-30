<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// One folder that holds everything a journey's task runs against: the bare remote, the project file, the recorded issue, the scripted job's output, the signing key and, once a build ran, the mirrors.
final readonly class TaskInstall
{
    public const string PROJECT = 'alpha';
    public const int ISSUE = 7;
    public const string ISSUE_TITLE = 'Charge shipping by weight';
    public const string BRANCH = 'intakt/issue-7';
    private const string PROJECTS = <<<'YAML'
        projects:
            alpha:
                watch: { repository: repos/alpha, base: main, task: Review the pull request., github: acme/alpha }
                review_job: { image: intakt-job/alpha:review }
                tiers:
                    strong: { provider: claude_code, model: claude-opus-5-5 }
                    standard: { provider: claude_code, model: claude-sonnet-5-5 }
                    light: { provider: claude_code, model: claude-haiku-5-5 }
                build: { tier: standard }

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
        $remote->handBack(self::BRANCH, $this->folder.'/job-output');
        $files->dumpFile($this->folder.'/intakt.yaml', self::PROJECTS);
        $files->dumpFile($this->folder.'/issues.json', $this->recordedIssues());
        // No pull request and no CI run, which is what the fill reads before it claims.
        $files->dumpFile($this->folder.'/ci-runs.json', '{}');
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', self::signingKeyIn($this->folder)])->mustRun();
    }

    public function remote(): TaskRemote
    {
        return new TaskRemote(self::remoteIn($this->folder));
    }

    // What every process of the journey gets: the container is built from the project file, and the recordings and the queue are read when a command runs.
    /**
     * @return array<string, string>
     */
    public function variables(): array
    {
        return [
            'INTAKT_CONFIG' => $this->folder.'/intakt.yaml',
            'BUILD_RECORDING' => $this->folder.'/issues.json',
            'REWORK_RECORDING' => $this->folder.'/ci-runs.json',
            'BUILD_JOB_OUTPUT' => $this->folder.'/job-output',
            // Made up per run: the scripted job starts no CLI, so nothing ever reads it.
            'CLAUDE_CODE_OAUTH_TOKEN' => bin2hex(random_bytes(8)),
            'INTAKT_JOURNEY_TASK' => $this->folder,
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
        ];
    }

    private function recordedIssues(): string
    {
        $issue = [
            'number' => self::ISSUE,
            'title' => self::ISSUE_TITLE,
            'body' => 'Charge shipping by the weight of the parcel.',
            'labels' => [['name' => 'intakt']],
            'user' => ['login' => 'maintainer'],
            'updated_at' => '2026-12-01T09:00:00+00:00',
        ];

        return json_encode([$issue], JSON_THROW_ON_ERROR);
    }
}
