<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use NoDiscard;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// Started through setsid, so the command and every process it starts share one new session and process group that outlive the leader, and each one inherits the marker in its environment. A descendant that both starts a session of its own and clears its environment carries neither, so the drain cannot find it: a known limit, documented in docs/architecture/lanes.md, not one code can close.
final readonly class DeployProcesses
{
    public const string MARKER = 'INTAKT_DEPLOY_MARKER';

    // The launcher waits for one line before it becomes setsid, so its pid, which setsid makes the group's id, is read while it surely still runs; "--" keeps a dash-led command name from being read as an option of setsid.
    private const string LAUNCHER = 'read -r _ && exec setsid -- "$@"';

    /**
     * @param non-empty-list<string>        $command
     * @param Closure(string, string): void $output  called with the stream's type and each piece of the command's output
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

        return new DeployRun(0 === $launcher->wait() ? DeployEnd::Succeeded : DeployEnd::Failed, $group, $marker);
    }
}
