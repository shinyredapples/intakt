<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use NoDiscard;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// Started through setsid, so the command and every process it starts share one new session and process group that outlive the leader, and each one inherits the marker in its environment. A descendant that leaves the group (a session of its own, or setpgid() within the same session) and also clears its environment carries neither, so the drain cannot find it: a known limit, documented in docs/architecture/lanes.md, not one code can close.
final readonly class DeployProcesses
{
    public const string MARKER = 'INTAKT_DEPLOY_MARKER';

    // The launcher waits for one line before it becomes setsid, so its pid, which setsid makes the group's id, is read while it surely still runs; "--" keeps a dash-led command name from being read as an option of setsid.
    private const string LAUNCHER = 'read -r _ && exec setsid -- "$@"';

    public function __construct(private DeployGroupCleanup $cleanup = new DeployGroupCleanup())
    {
    }

    /**
     * @param non-empty-list<string>        $command
     * @param Closure(string, string): void $output
     */
    #[NoDiscard]
    public function run(array $command, Closure $output): DeployRun
    {
        $marker = bin2hex(random_bytes(16));
        $go = new InputStream();
        $launcher = new Process(
            ['sh', '-c', self::LAUNCHER, 'sh', ...$command],
            env: [self::MARKER => $marker],
            input: $go,
            timeout: null,
        );

        $launcher->start($output);
        $group = $launcher->getPid();
        $go->write("\n");
        $go->close();

        // A leader ended by a signal is a failed deploy, and its group and marker are kept, because its descendants may still run.
        try {
            $end = 0 === $launcher->wait() ? DeployEnd::Succeeded : DeployEnd::Failed;
        } catch (ProcessSignaledException) {
            $end = DeployEnd::Failed;
        }

        // Cleaned before the result is returned; a group that cannot be shown to be gone ends the deploy as not cleaned up, whatever the leader's own end was.
        if (!$this->cleanup->clean($group)) {
            $end = DeployEnd::NotCleanedUp;
        }

        return new DeployRun($end, $group, $marker);
    }
}
