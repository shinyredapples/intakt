<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class CommitSubjectsGate implements Gate
{
    private const string CONVENTIONAL_SUBJECT = '/^(feat|fix|docs|refactor|test|perf|build|ci|chore|revert|style)(\([a-z0-9._\/-]+\))?!?: \S.*$/';
    private const int MAXIMUM_LENGTH = 100;

    public function __construct(private ?string $testMerge = null)
    {
    }

    public function name(): string
    {
        return 'commits';
    }

    public function run(Workspace $workspace): GateResult
    {
        $mergeBase = $workspace->mergeBase();

        if (!$workspace->hasGit()) {
            return GateResult::passedBecause($this->name(), 'skipped, no git history in this tree');
        }

        if (null === $mergeBase) {
            return GateResult::failedBecause($this->name(), 'no base branch found, pass --base=<ref>');
        }

        $log = $workspace->git(['log', '-z', '--format=%H%x09%P%x09%B', $mergeBase.'..HEAD']);

        if (!$log->succeeded()) {
            return GateResult::failedBecause($this->name(), 'git log failed: '.$log->firstErrorLine());
        }

        $findings = $this->nonConformingCommits($workspace, $log->output);

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    /**
     * @return list<string>
     */
    private function nonConformingCommits(Workspace $workspace, string $log): array
    {
        $findings = [];
        $records = array_values(array_filter(explode("\0", $log), static fn (string $record): bool => '' !== trim($record)));

        foreach ($records as $record) {
            [$hash, $parents, $message] = explode("\t", ltrim($record, "\n"), 3) + ['', '', ''];

            if ($this->isGithubTestMerge($workspace, $hash, $parents)) {
                continue;
            }

            $findings = [...$findings, ...$this->subjectFindings($hash, $message), ...$this->referenceFindings($hash, $message)];
        }

        return $findings;
    }

    private function isGithubTestMerge(Workspace $workspace, string $hash, string $parents): bool
    {
        if (null === $this->testMerge) {
            return false;
        }

        $fields = explode(':', $this->testMerge);
        $parentHashes = explode(' ', $parents);

        if (2 !== count($fields)) {
            return false;
        }

        [$merge, $head] = $fields;

        if ('' === $merge || $hash !== $merge || 2 !== count($parentHashes) || $parentHashes[1] !== $head) {
            return false;
        }

        return $this->isOnBaseBranch($workspace, $parentHashes[0]);
    }

    // Because GitHub builds the test merge on the current base tip, which can be newer than the base the event reports.
    private function isOnBaseBranch(Workspace $workspace, string $commit): bool
    {
        $baseTip = $workspace->baseTip();

        return null !== $baseTip && $workspace->git(['merge-base', '--is-ancestor', $commit, $baseTip])->succeeded();
    }

    /**
     * @return list<string>
     */
    private function subjectFindings(string $hash, string $message): array
    {
        $subject = $this->subjectOf($message);

        return $this->conforms($subject) ? [] : [substr($hash, 0, 8).' '.$subject];
    }

    // Because git's %s joins the lines of the first paragraph with spaces, and the subject check has always read %s.
    private function subjectOf(string $message): string
    {
        $paragraph = preg_split('/\n[ \t]*\n/', trim($message), 2)[0] ?? '';

        return (string) preg_replace('/[ \t]*\n[ \t]*/', ' ', $paragraph);
    }

    private function conforms(string $subject): bool
    {
        return mb_strlen($subject) <= self::MAXIMUM_LENGTH && 1 === preg_match(self::CONVENTIONAL_SUBJECT, $subject);
    }

    /**
     * @return list<string>
     */
    private function referenceFindings(string $hash, string $message): array
    {
        $findings = [];

        foreach (new OtherProjectReferences()->in($message) as [$line, $reference]) {
            $findings[] = substr($hash, 0, 8).' '.(1 === $line ? 'subject' : 'message line '.$line).': '.$reference
                .' links another project; put it in backticks or add <!-- upstream-link: <reason> --> on its line';
        }

        return $findings;
    }
}
