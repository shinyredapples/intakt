<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\UntouchedAuditFailures;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\ChangedFile;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OpenChangesAboveReserve;
use Intakt\Plugin\Forge\Contract\TestedBase;
use Override;

// The second blocker route, and what starts the audit of main while its CI is green: a gate failing on other pull requests' heads that hold its inputs exactly as main does fails because of main (docs/design/05-architecture/08-merge.md#blockers).
final readonly class FindUntouchedGateFailures implements UntouchedAuditFailures
{
    // Only the audit's, because no other gate is decided from other heads. They include the code that runs and reports the gate, because a head that changes that code runs a check of its own and can print any summary; a path ending in "/" names its whole folder.
    private const array INPUTS = ['composer.json', 'composer.lock', 'bin/check', 'config/gates/', '.github/'];

    // Two, because one pull request's head is code no reviewer has merged, and one head alone could fail for a reason of its own.
    private const int HEADS_NEEDED = 2;

    public function __construct(
        private OpenChanges $changes,
        private OpenChangesAboveReserve $spareChanges,
        private ChangedFilesBetween $files,
        private CiGateEvidence $evidence,
    ) {
    }

    // Every open head counts, because no fix has to exist yet. Only above the forge's reserve, because this look can wait and below it the calls belong to the heads.
    #[Override]
    public function latestOn(string $project, ForgeBranch $main): ?DateTimeImmutable
    {
        return $this->latestAmong($project, $main, $this->spareChanges->listOpenAboveReserve($project));
    }

    // Null also when the fix leaves the gate's inputs alone, because then nothing says that this head fixes it.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function latestFailureBeside(ReviewLaneHead $fix, ForgeBranch $main): ?DateTimeImmutable
    {
        return true === $this->touchesInputs($fix->project, new CommitRange($main->head, $fix->commitId())) ? $this->latestAmong($fix->project, $main, $this->peersOf($fix)) : null;
    }

    // The inputs are compared before a head's CI is read, because only a head that runs main's own check prints a summary worth reading, and a malformed one would end the look for every head.
    /**
     * @param list<OpenChange> $open
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    private function latestAmong(string $project, ForgeBranch $main, array $open): ?DateTimeImmutable
    {
        $failures = [];
        foreach ($open as $change) {
            if ($this->holdsInputsAsMain($project, new CommitRange($main->head, $change->head))) {
                $failures = [...$failures, ...$this->auditFailuresOn($project, $change)];
            }
        }

        return $this->latestWhenSeenOnEnoughHeads($this->testedOnMainsInputs($project, $main, $failures));
    }

    // Both ways, because a head that leaves the inputs alone may still stand on an older main whose inputs main has changed since.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function holdsInputsAsMain(string $project, CommitRange $mainToPeer): bool
    {
        return $mainToPeer->base->equals($mainToPeer->head)
            || false === $this->touchesInputs($project, $mainToPeer)
            && false === $this->touchesInputs($project, new CommitRange($mainToPeer->head, $mainToPeer->base));
    }

    // A list the forge could not give whole says nothing (null), because a cut-off list proves no path untouched.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function touchesInputs(string $project, CommitRange $commits): ?bool
    {
        $files = $this->files->changedFilesBetween($project, $commits);

        return $files instanceof ChangedFiles ? array_any(iterator_to_array($files, false), static fn (ChangedFile $file): bool => self::isInput($file->path)) : null;
    }

    private static function isInput(string $path): bool
    {
        return array_any(self::INPUTS, static fn (string $input): bool => $path === $input || (str_ends_with($input, '/') && str_starts_with($path, $input)));
    }

    // The head and the pull request are checked again, because the forge's answer is untrusted.
    /**
     * @return list<FailedCiGate>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    private function auditFailuresOn(string $project, OpenChange $open): array
    {
        return array_values(array_filter(
            $this->evidence->failedGatesOfChange($project, $open->id, $open->head),
            static fn (FailedCiGate $failed): bool => FailedCiGate::AUDIT === $failed->gate && $failed->head->equals($open->head) && $failed->origin->change instanceof ChangeId && $failed->origin->change->value === $open->id->value,
        ));
    }

    // The base must hold the inputs as main's pinned head does too, because the merge the run tested took them from the head and the base. Kept by base commit, because the other heads' runs mostly share a few bases and each comparison costs a forge read.
    /**
     * @param list<FailedCiGate> $failures
     *
     * @return list<FailedCiGate>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function testedOnMainsInputs(string $project, ForgeBranch $main, array $failures): array
    {
        $basesHolding = [];
        $tested = [];
        foreach ($failures as $failed) {
            $base = $this->mainBaseOf($failed, $main);
            if ($base instanceof CommitId && ($basesHolding[$base->hash] ??= $this->holdsInputsAsMain($project, new CommitRange($main->head, $base)))) {
                $tested[] = $failed;
            }
        }

        return $tested;
    }

    // A pull request's run tests its head merged into its base, so only a run merged into main says anything about main; a run that names no base proves nothing.
    private function mainBaseOf(FailedCiGate $failed, ForgeBranch $main): ?CommitId
    {
        return $failed->base instanceof TestedBase && $failed->base->branch === $main->name ? $failed->base->commit : null;
    }

    /**
     * @param list<FailedCiGate> $failures
     */
    private function latestWhenSeenOnEnoughHeads(array $failures): ?DateTimeImmutable
    {
        $heads = array_unique(array_map(static fn (FailedCiGate $failed): string => $failed->head->hash, $failures));
        if ([] === $failures || count($heads) < self::HEADS_NEEDED) {
            return null;
        }

        return max(array_map(static fn (FailedCiGate $failed): DateTimeImmutable => $failed->failedAt, $failures));
    }

    /**
     * @return list<OpenChange>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function peersOf(ReviewLaneHead $fix): array
    {
        return array_values(array_filter(
            $this->changes->listOpen($fix->project, null)->changes(),
            static fn (OpenChange $open): bool => $open->id->value !== $fix->change,
        ));
    }
}
