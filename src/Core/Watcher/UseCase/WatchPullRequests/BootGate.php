<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Review\Contract\MainCommit;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// A head goes back only when it fails while main boots, because a head that boots, a boot step that crashed and a main that does not boot all say nothing against the head; nothing here throws but a head the clone cannot fetch yet, because the gate must never stop the review.
#[AsAlias(HeadGate::class)]
final readonly class BootGate implements HeadGate
{
    // Nothing computes a fingerprint of the boot job's script yet, so one constant stands for it; changing docker/job/boot.sh means changing it.
    public const string BOOT_TOOLS = 'boot-job-3';
    // Written as the cause of the head_boot_skipped line, so a reader tells a head nobody booted from one that booted.
    public const string UNTRUSTED_AUTHOR = 'boot_skipped_untrusted_author';

    /**
     * @param array<string, string> $images
     */
    public function __construct(
        #[Autowire(service: 'query.bus')]
        private MessageBusInterface $queries,
        private AuthorTrust $authors,
        private BootResults $results,
        private WatcherLedger $ledger,
        private LoggerInterface $logger,
        private JobImages $jobImages,
        private ProbeCanaries $canaries,
        // The image is part of the boot tools, so main's result from another image (or from before the boot ran in a job) never judges a head.
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $images = [],
        // For a project without a review job image, so a project watched before the boot ran in a job keeps its boot gate without new configuration.
        #[Autowire(param: ReviewServices::BOOT_IMAGE)]
        private string $bootImage = 'intakt-boot',
    ) {
    }

    public function admit(WatchedProject $project, HeadDecision $green): HeadDecision
    {
        try {
            return $this->judged($project, $green);
            // Boundary: logs any failure of the gate and starts the review without it, because the boot only gates a review and must never stop it; a head the clone cannot fetch yet goes up as the wait for it, because the review could not start on it either and a later fetch must not let it start unbooted.
        } catch (Throwable $failure) {
            if (HeadNotFetched::isCauseOf($failure)) {
                throw $failure;
            }

            $this->logger->error('The boot gate failed, so the review starts without it.', ['exception' => $failure]);

            return $green;
        }
    }

    private function judged(WatchedProject $project, HeadDecision $green): HeadDecision
    {
        // Booting runs the head's code, in a job container but with egress to the registries, so only a trusted author's head boots; any other is reviewed unbooted: docs/design/05-architecture/14-threat-model.md
        if (!$this->authorTrusted($green)) {
            $this->ledger->headBootSkipped($project->name, $green);

            return $green;
        }

        $main = $this->mainCommit($project);
        $image = $this->imageOf($project);

        $mainAt = new BootAt($project->name, $project->source, $main, $image);
        $fingerprint = $this->toolFingerprintOf($image);

        if (!$this->mainBoots($mainAt, $fingerprint)) {
            return $green;
        }

        $headAt = new BootAt($project->name, $project->source, $green->change->head, $image, $green->change->id);
        $head = $this->results->ofHead($headAt, $main);

        if (BootState::Failed === $head->state) {
            return $green->sentBackFor(new FailedBoot($head->reason));
        }

        // Only after a boot that passed, because the canary runs on the instance the boot proved.
        if (BootState::Booted === $head->state) {
            $this->canaries->afterHeadBoot($headAt, $green, new BootKey($project->name, $main, $fingerprint));
        }

        return $green;
    }

    private function authorTrusted(HeadDecision $green): bool
    {
        try {
            return $this->authors->isAuthorTrusted($green->change->id, $green->change->head);
            // Boundary: logs a failed trust check and counts the author as untrusted, so the head is not booted (its review still starts), because a check that cannot answer must never let a head boot.
        } catch (Throwable $unanswered) {
            $this->logger->warning('The pull request author counts as untrusted, because the trust check failed.', ['change' => $green->change->id->value, 'exception' => $unanswered]);

            return false;
        }
    }

    private function mainCommit(WatchedProject $project): CommitId
    {
        $main = $this->queries->dispatch(new MainCommit($project->source))->last(HandledStamp::class)?->getResult();

        return $main instanceof CommitId ? $main : throw new LogicException('The main commit query did not answer a commit.');
    }

    // The id the tag names now, because a rebuild under the same tag must not let main's result from the old image judge a head booted in the new one; an image the engine does not know fails the gate, which the review then starts without.
    private function imageOf(WatchedProject $project): string
    {
        $image = $this->images[$project->name] ?? '';

        return $this->jobImages->idOf('' === $image ? $this->bootImage : $image);
    }

    // Hashed, because the key's column is shorter than an id with its tool name.
    private function toolFingerprintOf(string $image): string
    {
        return self::BOOT_TOOLS.' '.hash('sha256', $image);
    }

    private function mainBoots(BootAt $main, string $toolFingerprint): bool
    {
        return BootState::Booted === $this->results->ofMain($main, $toolFingerprint, fn (BootKey $key) => $this->canaries->afterMainBoot($key, $main))->state;
    }
}
