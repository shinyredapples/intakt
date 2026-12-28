<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Review\Contract\MainCommit;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRetry;
use Intakt\Core\Watcher\Domain\BootRetryState;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

// A head goes back only when it fails while main boots, because a head that boots, a boot step that crashed and a main that does not boot all say nothing against the head; once it failed and waits for a promised retry, only a boot that passes clears it. Nothing here throws but a head the clone cannot fetch yet and a ledger that cannot say whether a retry is owed, because the gate must never stop the review.
#[AsAlias(HeadGate::class)]
final readonly class BootGate implements HeadGate
{
    // Nothing computes a fingerprint of the boot job's script yet, so one constant stands for it; changing docker/job/boot.sh means changing it.
    public const string BOOT_TOOLS = 'boot-job-3';
    // Written as the cause of the head_boot_skipped line, so a reader tells a head nobody booted from one that booted.
    public const string UNTRUSTED_AUTHOR = 'boot_skipped_untrusted_author';
    // Short, because the head waits without an owner until then, and long enough that the retry is not the same moment again.
    private const int RETRY_AFTER_SECONDS = 60;
    // One wait per retry the head was promised before, growing because a rate limit lifts only after a while, and under an hour in all because the waiting head still counts against the review cap.
    private const array DOWNLOAD_RETRY_AFTER_SECONDS = [120, 600, 1800];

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
        private BootRetries $retries,
        private ClockInterface $clock,
        // The image is part of the boot tools, so main's result from another image (or from before the boot ran in a job) never judges a head.
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $images = [],
        // For a project without a review job image, so a project watched before the boot ran in a job keeps its boot gate without new configuration.
        #[Autowire(param: ReviewServices::BOOT_IMAGE)]
        private string $bootImage = 'intakt-boot',
    ) {
    }

    // The retry is read outside every boundary, because an unreadable ledger must leave the head due and not admit one that failed.
    public function admit(WatchedProject $project, HeadDecision $green): HeadDecision
    {
        $retry = $this->retries->of($project->name, $green->change);

        return match ($retry->state) {
            BootRetryState::Owed => $this->retried($project, $green, $retry),
            BootRetryState::Exhausted => $green->sentBackFor($retry->failure()),
            BootRetryState::Available, BootRetryState::Spent => $this->judgedOrGreen($project, $green, $retry),
        };
    }

    // Only a fresh boot that passes on the same head with green CI admits it, because its earlier failure is confirmed and only such a boot disproves it; anything else, a crash and a failure of the gate included, waits for a retry that is left or hands the head back. A refused download or a first silent timeout of main does neither, because the head was not tried, so its retry stays owed and main's result is asked for again.
    private function retried(WatchedProject $project, HeadDecision $green, BootRetry $retry): HeadDecision
    {
        if (!$green->hasGreenCi()) {
            return $this->notRecovered($green, new FailedBoot('the review lane admitted it by age before its CI finished, so the head was not booted again'), $retry);
        }

        if ($retry->isStillAheadAt($this->clock->now())) {
            return $green->bootsAgainAt($retry->failure(), $retry->dueAt());
        }

        $failed = $this->failedAgain($project, $green);

        return match (true) {
            !$failed instanceof FailedBoot => $green,
            $failed->mainBootsAgain => $green->keepsItsRetry($retry->failure(), $retry->dueAt(), $this->secondsFromNow(self::RETRY_AFTER_SECONDS)),
            default => $this->notRecovered($green, $failed, $retry),
        };
    }

    // With both reasons once no retry is left, so its owner sees what the retries were for and what the last one said.
    private function notRecovered(HeadDecision $green, FailedBoot $boot, BootRetry $retry): HeadDecision
    {
        $retryAt = $this->nextRetryAt($boot, $retry);

        return $retryAt instanceof DateTimeImmutable ? $green->bootsAgainAt($boot, $retryAt) : $green->sentBackFor($retry->failure()->notRecoveredBecause($boot->reason, $retry->promised));
    }

    // An empty log gets a retry only as the head's first, while refused downloads share all of them, because the first says nothing of the head's code only once and the second is no fault of the head however often it comes; every other failure has an owner at once.
    private function nextRetryAt(FailedBoot $boot, BootRetry $retry): ?DateTimeImmutable
    {
        $wait = match (true) {
            $boot->downloadRefused => self::DOWNLOAD_RETRY_AFTER_SECONDS[$retry->promised] ?? null,
            $boot->isEmptyLogTimeout() && 0 === $retry->promised => self::RETRY_AFTER_SECONDS,
            default => null,
        };

        return null === $wait ? null : $this->secondsFromNow($wait);
    }

    // Null when the head booted, because only then is there nothing to hand back.
    private function failedAgain(WatchedProject $project, HeadDecision $green): ?FailedBoot
    {
        try {
            return $this->failureOfAFreshBoot($project, $green);
            // Boundary: logs any failure of the gate and names it as the reason the head goes back, because a gate that fails must not admit a head whose earlier boot failed; a head the clone cannot fetch yet goes up as the wait for it, so the retry is still owed.
        } catch (Throwable $failure) {
            if (HeadNotFetched::isCauseOf($failure)) {
                throw $failure;
            }

            $this->logger->error('The boot gate failed on a promised retry of a head, so the head goes back.', ['exception' => $failure]);

            return new FailedBoot('the boot gate failed ('.$failure::class.')');
        }
    }

    private function failureOfAFreshBoot(WatchedProject $project, HeadDecision $green): ?FailedBoot
    {
        if (!$this->authorTrusted($green)) {
            return new FailedBoot('its author is not trusted, or the trust check failed, so the head was not booted again');
        }

        $head = $this->headBootedLikeMain($project, $green);

        if ($head instanceof FailedBoot) {
            return $head;
        }

        return match ($head->state) {
            BootState::Booted => null,
            BootState::Failed => FailedBoot::of($head),
            BootState::Crashed => new FailedBoot('the boot step crashed: '.$head->reason),
        };
    }

    private function authorTrusted(HeadDecision $green): bool
    {
        try {
            return $this->authors->isAuthorTrusted($green->change->id, $green->change->head);
            // Boundary: logs a failed trust check and counts the author as untrusted, so the head is not booted, because a check that cannot answer must never let a head boot.
        } catch (Throwable $unanswered) {
            $this->logger->warning('The pull request author counts as untrusted, because the trust check failed.', ['change' => $green->change->id->value, 'exception' => $unanswered]);

            return false;
        }
    }

    // A failed boot when main does not boot, because the head is then not booted at all and only an owed retry asks why.
    private function headBootedLikeMain(WatchedProject $project, HeadDecision $green): BootOutcome|FailedBoot
    {
        $main = $this->mainCommit($project);
        $image = $this->imageOf($project);

        $mainAt = new BootAt($project->name, $project->source, $main, $image);
        $fingerprint = $this->toolFingerprintOf($image);

        $mainFailed = FailedBoot::becauseOfMain($this->results->ofMain($mainAt, $fingerprint, fn (BootKey $key) => $this->canaries->afterMainBoot($key, $mainAt)));

        if ($mainFailed instanceof FailedBoot) {
            return $mainFailed;
        }

        $headAt = new BootAt($project->name, $project->source, $green->change->head, $image, $green->change->id);
        $head = $this->results->ofHead($headAt, $main);

        // Only after a boot that passed, because the canary runs on the instance the boot proved.
        if (BootState::Booted === $head->state) {
            $this->canaries->afterHeadBoot($headAt, $green, new BootKey($project->name, $main, $fingerprint));
        }

        return $head;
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

    private function secondsFromNow(int $seconds): DateTimeImmutable
    {
        return $this->clock->now()->modify(sprintf('+%d seconds', $seconds));
    }

    private function judgedOrGreen(WatchedProject $project, HeadDecision $green, BootRetry $retry): HeadDecision
    {
        try {
            return $this->judged($project, $green, $retry);
            // Boundary: logs any failure of the gate and starts the review without it, because the boot only gates a review and must never stop it; a head the clone cannot fetch yet goes up as the wait for it, because the review could not start on it either and a later fetch must not let it start unbooted.
        } catch (Throwable $failure) {
            if (HeadNotFetched::isCauseOf($failure)) {
                throw $failure;
            }

            $this->logger->error('The boot gate failed, so the review starts without it.', ['exception' => $failure]);

            return $green;
        }
    }

    private function judged(WatchedProject $project, HeadDecision $green, BootRetry $retry): HeadDecision
    {
        // Booting runs the head's code, in a job container but with egress to the registries, so only a trusted author's head boots; any other is reviewed unbooted: docs/design/05-architecture/14-threat-model.md
        if (!$this->authorTrusted($green)) {
            $this->ledger->headBootSkipped($project->name, $green);

            return $green;
        }

        $head = $this->headBootedLikeMain($project, $green);

        return $head instanceof BootOutcome && BootState::Failed === $head->state ? $this->refused($green, FailedBoot::of($head), $retry) : $green;
    }

    // Without a retry on a head already sent back, because its lane entry is parked with its owner, so a promise would wait for an admission that never comes.
    private function refused(HeadDecision $green, FailedBoot $boot, BootRetry $retry): HeadDecision
    {
        $retryAt = BootRetryState::Available === $retry->state && $green->hasGreenCi() ? $this->nextRetryAt($boot, $retry) : null;

        return $retryAt instanceof DateTimeImmutable ? $green->bootsAgainAt($boot, $retryAt) : $green->sentBackFor($boot);
    }
}
