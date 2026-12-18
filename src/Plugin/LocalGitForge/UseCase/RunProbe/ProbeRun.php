<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\RunProbe;

use Closure;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\InstallEnd;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\ProbeSandbox;
use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxErrors;
use Throwable;

// Runs one probe through the project's bin/probe in a throwaway export of the commit with no .git, with its install and its run in a sandbox that hides the live repository and the booting install's credentials, and the run cut off the network; the export is removed after the run, so nothing the probe writes reaches the branch or the repository.
final readonly class ProbeRun
{
    // Both from the harness commit, because bin/probe boots the instance through bin/instance, and a head must not change the path that judges it.
    private const array HARNESS = ['bin/instance', 'bin/probe'];

    private const array INSTALL_FILES = ['composer.json', 'composer.lock'];

    private const array REGULAR_FILE_MODES = ['100644', '100755'];

    // Hidden like the booting install's home, because its folder holds its own credentials (its environment files) and its database.
    private const string INSTALL_FOLDER = __DIR__.'/../../../../..';

    // One stream in the order the probe wrote it, because a probe's output reads as one log.
    private const array OUTPUT_AND_ERRORS = ['sh', '-c', 'exec "$@" 2>&1', 'sh'];

    // The tail only, because a probe that prints without end must not fill the ledger or a prompt.
    private const int KEPT_OUTPUT_BYTES = 8192;

    // Kept before the tail and handed on unshown, so the review redacts a credential the cut fell in whole before it shows the same tail.
    private const int CONTEXT_BYTES = Redaction::LONGEST_HELD;

    // Kept beyond the tail, so the cut can move back to the first byte of the character it falls in and still lies in what was kept.
    private const int UTF8_LONGEST = 4;

    private const int INSTALL_SECONDS = 600;

    // bin/instance's kill exit, whatever was printed around it, because the killed command's children can still print during its cleanup.
    private const int KILLED_EXIT = 124;

    // The lines bin/probe prints last when it started no probe, so harness diagnostics are never a run's evidence.

    private const string NOT_READY = 'the instance did not become ready: ';

    private const string NOT_STARTED = 'cannot start the offline instance';

    private const string NO_TEST = 'PHPUnit ran no test';

    // Above the 60 seconds bin/instance gives the probe, so its own kill with 124 comes first, and below the boot limit plus that, so a hanging boot ends too.
    private const int PROBE_SECONDS = 240;

    public function __construct(
        private CommitSnapshots $snapshots = new CommitSnapshots(),
    ) {
    }

    // Every failure of the step itself is a broken path, because a probe step that throws would stop the review it only serves.
    public function of(RunProbe $run): ProbeOutcome
    {
        // Before any snapshot, so a review that spent its budget pays no install either.
        if (!$run->budget->allowsARun()) {
            return ProbeOutcome::outOfBudget($run->budget->spent());
        }

        $started = hrtime(true);

        try {
            $forge = $this->snapshots->forgeFor($run->at->source);
            $harness = $this->harnessAt($forge, $run->harness);

            if (!is_array($harness)) {
                return ProbeOutcome::pathBroken($harness);
            }

            $lockFailure = $this->installsAsMain($forge, $run) ? ProbeState::MainLockFailed : ProbeState::HeadLockFailed;
            $hidden = $this->hiddenFor($run->at->source->repository, $forge->gitCommonDirectory());

            return $this->snapshots->withExportOf(
                $forge,
                $run->at->commit,
                function (string $snapshot) use ($hidden, $harness, $run, $lockFailure, $started): ProbeOutcome {
                    $sandbox = $this->snapshots->sandboxOf($snapshot, $hidden);

                    // In whole seconds, so a last second still installs.
                    $install = self::installSecondsOf($run->withinSeconds, intdiv(hrtime(true) - $started, 1_000_000_000));

                    if ($install <= 0) {
                        return ProbeOutcome::pathBroken(sprintf('The harness read and the export took all of the %d seconds.', $run->withinSeconds));
                    }

                    return $this->linkedFolderIn($sandbox) ?? $this->installFailureIn($sandbox, $lockFailure, $install) ?? $this->placedAndRunIn($sandbox, $harness, $this->afterTheInstall($run, $started));
                },
            );
            // Boundary: turns any failure of the probe step into a broken path, so the caller records it instead of failing with it.
        } catch (Throwable $crash) {
            return ProbeOutcome::pathBroken($crash->getMessage());
        }
    }

    // All of Composer's own limit without a caller's limit, because a canary has no job to end before.
    public static function installSecondsOf(?int $within, int $spent): int
    {
        return null === $within ? self::INSTALL_SECONDS : min(self::INSTALL_SECONDS, $within - $spent);
    }

    // The content of each harness file, or the reason it cannot be placed.
    /**
     * @return array<string, string>|string
     */
    private function harnessAt(LocalGitForge $forge, CommitId $harness): array|string
    {
        $files = [];

        foreach (self::HARNESS as $path) {
            // Because the content read of a link is the path it points to, so placing it would write that path as the harness, which PHP prints and exits 0 with.
            if (!$forge->holdsRegularFileAt($harness, $path)) {
                return sprintf('%s is not a regular file at the harness commit, so it cannot be placed as the harness.', $path);
            }

            $file = $forge->fileAt($harness, $path);

            // Because a binary file is read by its size only, so placing it would write that name instead of the harness.
            if (null !== $file->binaryBytes) {
                return sprintf('%s is a binary file of %d bytes, not a harness.', $path, $file->binaryBytes);
            }

            $files[$path] = $file->content;
        }

        return $files;
    }

    // Main's install only when the commit carries main's manifest and lock file byte for byte, because a head that edits either can fail an install that main's own would pass; a lock file missing at both counts as the same only beside the same manifest, which both files are compared for. By blob id, because the content read of a binary file names only its size.
    private function installsAsMain(LocalGitForge $forge, RunProbe $run): bool
    {
        return array_all(self::INSTALL_FILES, fn (string $path): bool => $this->isMainsOwn($forge->entryAt($run->at->commit, $path), $forge->entryAt($run->harness, $path)));
    }

    // Missing at both, or a regular file with the same blob at both. A link, a folder or a gitlink at either commit is the head's own, because a link's blob is only the path it points to, which stays the same while the file there changes, and a folder or a gitlink is no file the install could read as main's.
    /**
     * @param array{mode: string, id: string}|null $head
     * @param array{mode: string, id: string}|null $harness
     */
    private function isMainsOwn(?array $head, ?array $harness): bool
    {
        if (null === $head || null === $harness) {
            return $head === $harness;
        }

        return in_array($head['mode'], self::REGULAR_FILE_MODES, true)
            && in_array($harness['mode'], self::REGULAR_FILE_MODES, true)
            && $head['id'] === $harness['id'];
    }

    // The Git folder too, because a repository that is itself a worktree keeps its Git metadata outside its folder, which the commit's code could otherwise find by its path. The temp folder too, because it holds other reviews' snapshots and exports; this export and its scratch home lie inside it and are bound back after the hiding.
    /**
     * @return list<string>
     */
    private function hiddenFor(string $repository, string $gitFolder): array
    {
        $folders = array_filter(
            [$repository, $gitFolder, (string) getenv('HOME'), (string) getenv('COMPOSER_HOME'), self::INSTALL_FOLDER, sys_get_temp_dir()],
            static fn (string $folder): bool => '' !== $folder && is_dir($folder),
        );

        return array_values(array_unique(array_map(static fn (string $folder): string => (string) realpath($folder), $folders)));
    }

    // Before the install, so a linked folder is a broken path whatever the lock and costs no install, and again after it, because the install runs the commit's Composer plugins, which can replace a folder with a link.
    private function linkedFolderIn(ProbeSandbox $sandbox): ?ProbeOutcome
    {
        foreach ([dirname(self::HARNESS[0]), ProbeFile::FOLDER] as $folder) {
            if (!$this->snapshots->hasPlainFolder($sandbox->snapshot, $folder)) {
                return ProbeOutcome::pathBroken(sprintf('The commit has a %s that is not a plain folder, so the probe cannot be placed in it.', $folder));
            }
        }

        return null;
    }

    // A composer that cannot run is the step's fault whatever the lock; a failed install is told apart by whose lock it used. Its error output as a tail like the probe's, because a long install log must not fill the ledger or a prompt either.
    private function installFailureIn(ProbeSandbox $sandbox, ProbeState $lockFailure, int $seconds): ?ProbeOutcome
    {
        $install = $this->snapshots->installIn($sandbox, $seconds, self::KEPT_OUTPUT_BYTES + self::UTF8_LONGEST + self::CONTEXT_BYTES);

        return match ($install->end) {
            InstallEnd::Installed => null,
            InstallEnd::CouldNotRun => $this->withTailOf($install->errorOutput, static fn (string $tail): ProbeOutcome => ProbeOutcome::pathBroken('composer could not run: '.$tail)),
            InstallEnd::TimedOut => $this->lockFailed($lockFailure, sprintf('composer install passed its time limit of %d seconds.', $seconds)),
            InstallEnd::Failed => $this->withTailOf($install->errorOutput, fn (string $tail): ProbeOutcome => $this->lockFailed($lockFailure, 'composer install failed: '.$tail)),
        };
    }

    // The budget cut to what the caller's limit leaves after the install, so both end within it; only this cut can leave it no seconds.
    private function afterTheInstall(RunProbe $run, int|float $started): RunProbe
    {
        if (null === $run->withinSeconds) {
            return $run;
        }

        $left = max(0, $run->withinSeconds - (int) ceil((hrtime(true) - $started) / 1e9));

        return new RunProbe($run->at, $run->harness, $run->probe, new ProbeBudget($run->budget->runs, $run->budget->limitFor($left)), $run->withinSeconds);
    }

    /**
     * @param array<string, string> $harness
     */
    private function placedAndRunIn(ProbeSandbox $sandbox, array $harness, RunProbe $run): ProbeOutcome
    {
        $probe = $run->probe;
        $linked = $this->linkedFolderIn($sandbox);

        if ($linked instanceof ProbeOutcome) {
            return $linked;
        }

        foreach ($harness as $path => $content) {
            $this->snapshots->place($sandbox->snapshot, $path, $content);
        }

        $this->snapshots->place($sandbox->snapshot, $probe->path(), $probe->content);
        $limit = $run->budget->limitFor(self::PROBE_SECONDS);

        return $limit > 0 ? $this->ranIn($sandbox, $run, $limit) : ProbeOutcome::pathBroken(sprintf('The install took all of the %d seconds the probe was given, so the probe did not run.', $run->withinSeconds));
    }

    // A probe stopped at its limit is the probe's outcome, not a crash, so its review learns it ran out of time and is charged the time it took; only from the sandbox's ready line, because before that no probe ran, and the setup's mounts are not the probe's to pay.
    private function ranIn(ProbeSandbox $sandbox, RunProbe $run, int $limit): ProbeOutcome
    {
        $tail = '';
        $errors = new SandboxErrors(self::KEPT_OUTPUT_BYTES + self::UTF8_LONGEST);
        $step = $this->snapshots->offlineStepIn($sandbox, [...self::OUTPUT_AND_ERRORS, PHP_BINARY, self::HARNESS[1], $run->probe->path()], $limit);
        $exitCode = $this->snapshots->finished($step, $errors, static function (string $chunk) use (&$tail): void {
            $tail = substr($tail.$chunk, -(self::KEPT_OUTPUT_BYTES + self::UTF8_LONGEST + self::CONTEXT_BYTES));
        });
        $seconds = $errors->secondsSinceReady();

        // A sandbox that never printed its ready line never started the probe, so the step is broken and the review is charged nothing.
        if (null === $exitCode && !$errors->started()) {
            return ProbeOutcome::pathBroken(sprintf('The probe sandbox did not become ready within %d seconds.', $limit));
        }

        if (null === $exitCode) {
            return ProbeOutcome::timedOut(sprintf('%s passed its time limit of %d seconds.', self::HARNESS[1], $limit), $seconds);
        }

        if (!$errors->started()) {
            return ProbeOutcome::pathBroken('The probe sandbox could not start: '.$errors->output());
        }

        return $this->withTailOf($tail, fn (string $output): ProbeOutcome => $this->harnessEndOf($output, $exitCode, $seconds));
    }

    // A run only when it did not end with the kill's exit, bin/probe's last line ends with the exit its process really ended with, and the line before is no harness stop, because the harness's own stops exit through it too. Only those two lines, so a probe that prints a harness line earlier cannot recast its run; one printing it last only loses its own evidence, and every outcome here is charged its time.
    private function harnessEndOf(string $output, int $exitCode, float $seconds): ProbeOutcome
    {
        $lines = explode("\n", rtrim($output, "\n"));
        $before = $lines[count($lines) - 2] ?? '';

        return match (true) {
            self::KILLED_EXIT === $exitCode => ProbeOutcome::timedOut('bin/instance killed it at its own time limit, or it exited with that code.', $seconds),
            !str_ends_with(end($lines), sprintf('exit code: %d', $exitCode)) => ProbeOutcome::pathBroken('bin/probe ran no probe to its end: '.$output, $seconds),
            0 !== $exitCode && (str_contains($before, self::NOT_READY) || str_contains($before, self::NO_TEST) || str_ends_with($before, self::NOT_STARTED)) => ProbeOutcome::pathBroken('bin/probe ran no probe to its end: '.$output, $seconds),
            default => ProbeOutcome::ran($exitCode, $output, $seconds),
        };
    }

    // Of the last bytes kept (for a run, a few more than are shown, so a cut is told apart), starting at a whole UTF-8 character, because a cut through one would leave bytes that the review's prompt cannot encode. Scrubbed, because a probe that prints binary data writes bytes that are no UTF-8 at all. The cut is marked only before a tail that shows text besides bin/probe's exit line, because the marker would make a blank run look printed and so evidence.
    /**
     * @param Closure(string): ProbeOutcome $outcome
     */
    private function withTailOf(string $kept, Closure $outcome): ProbeOutcome
    {
        $tail = strlen($kept) > self::KEPT_OUTPUT_BYTES ? mb_strcut($kept, strlen($kept) - self::KEPT_OUTPUT_BYTES, null, 'UTF-8') : $kept;
        $cut = $tail !== $kept && '' !== trim((string) preg_replace('/exit code: -?\d+\n?\z/', '', $tail));
        $shown = mb_scrub($cut ? '...'.$tail : $tail, 'UTF-8');

        return $outcome($shown)->cutAfter($cut ? substr($kept, 0, strlen($kept) - strlen($tail)) : null, $shown);
    }

    private function lockFailed(ProbeState $lockFailure, string $reason): ProbeOutcome
    {
        return ProbeState::MainLockFailed === $lockFailure ? ProbeOutcome::mainLockFailed($reason) : ProbeOutcome::headLockFailed($reason);
    }
}
