<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\CommitId;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// Runs Intakt's own canary through the probe path after a boot that passed, so a broken path marks probes unavailable and raises an infrastructure alert instead of reading as findings against the head; nothing here throws, because the canary only serves the review.
final readonly class ProbeCanaries
{
    public const string KNOWN_LINE = 'intakt probe canary: the instance answered';

    public const string NAME = 'IntaktProbeCanary.php';

    // Asks the instance bin/probe booted, so one line proves the boot, the probe's own namespace and its loopback; errors are ignored, because the app answers / on the instance's port with 400.
    public const string SCRIPT = <<<'PHP'
        <?php

        $answer = @file_get_contents(getenv('INTAKT_INSTANCE_URL').'/', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));

        if (false === $answer) {
            fwrite(STDERR, "the instance did not answer\n");
            exit(1);
        }

        echo "intakt probe canary: the instance answered\n";

        PHP;

    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private WatcherLedger $ledger,
        private Redactor $redactor,
        private LoggerInterface $logger,
    ) {
    }

    public function afterMainBoot(BootKey $key, ChangeSource $source): void
    {
        $this->guarded(function () use ($key, $source): void {
            $failure = $this->failureOf($this->canaryAt(new BootAt($source, $key->main), $key->main));

            if (null !== $failure) {
                $this->ledger->probePathBrokenAtMain($key, $failure);
            }
        });
    }

    public function afterHeadBoot(WatchedProject $project, HeadDecision $green, CommitId $main): void
    {
        $this->guarded(function () use ($project, $green, $main): void {
            $head = $this->canaryAt(new BootAt($project->source, $green->change->head), $main);
            $failure = $this->failureOf($head);

            if (null === $failure) {
                return;
            }

            $this->ledger->probesUnavailable($project->name, $green, $failure);

            if ($this->pathBroken($project, $head, $main)) {
                $this->ledger->probePathBrokenAtHead($project->name, $green, $failure);
            }
        });
    }

    private function canaryAt(BootAt $at, CommitId $harness): ProbeOutcome
    {
        try {
            $answer = $this->queries->dispatch(new RunProbe($at, $harness, new ProbeFile(self::NAME, self::SCRIPT)))->last(HandledStamp::class)?->getResult();
            // Boundary: a probe query that throws is a broken probe path, so the head's probes are marked unavailable rather than the review stopped.
        } catch (Throwable $failure) {
            return ProbeOutcome::pathBroken($failure::class.': '.$failure->getMessage());
        }

        return $answer instanceof ProbeOutcome ? $answer : ProbeOutcome::pathBroken('The probe query did not answer an outcome.');
    }

    // Scrubbed and redacted, because the reason carries a tool's output and is stored in the ledger and shown.
    private function failureOf(ProbeOutcome $outcome): ?string
    {
        $failure = match (true) {
            ProbeState::Ran !== $outcome->state => $outcome->output,
            0 === $outcome->exitCode && in_array(self::KNOWN_LINE, explode("\n", $outcome->output), true) => null,
            default => sprintf('the canary probe ended with exit code %d without its line: %s', $outcome->exitCode, trim($outcome->output)),
        };

        return null === $failure ? null : $this->redactor->redact(mb_scrub($failure, 'UTF-8'));
    }

    /**
     * @param Closure(): void $work
     */
    private function guarded(Closure $work): void
    {
        try {
            $work();
            // Boundary: logs a canary that could not be recorded and lets the review go on, because the canary only serves the review and must never stop it.
        } catch (Throwable $failure) {
            $this->logger->error('The probe canary could not be recorded, so the review goes on without it.', ['exception' => $failure]);
        }
    }

    // Compared with main's canary, because a head can break its own probe path (its test bootstrap, its own lock file), which marks its probes unavailable but is no fault of the tools.
    private function pathBroken(WatchedProject $project, ProbeOutcome $head, CommitId $main): bool
    {
        return match ($head->state) {
            ProbeState::MainLockFailed => true,
            ProbeState::HeadLockFailed => false,
            default => null !== $this->failureOf($this->canaryAt(new BootAt($project->source, $main), $main)),
        };
    }
}
