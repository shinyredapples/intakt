<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A later change replaces an earlier one's row whatever their issue numbers, so the fragments need the order they reached the branch.
final readonly class HighlightHistory
{
    private const int UNBORN_HEAD = 1;

    public function __construct(
        private ProcessRunner $runner = new ProcessRunner(),
    ) {
    }

    public function orderOn(string $root): HighlightOrder|string
    {
        // First-parent history, because on the main branch a merge or squash commit adds a change's fragment when it is merged; a merge that adds several is read further, along its merged parent's own first-parent history.
        $head = file_exists($root.'/.git') ? $this->runner->git(['rev-parse', '--verify', '--quiet', 'HEAD'], $root) : null;

        // With --quiet, exit status 1 is a branch without commits; any other failure is history git cannot read.
        if (!$head instanceof ProcessResult || self::UNBORN_HEAD === $head->exitCode) {
            return new HighlightOrder();
        }

        $unreadable = $this->unreadableHistoryFinding($root, $head);

        if (null !== $unreadable) {
            return $unreadable;
        }

        // Every later read names the commit HEAD resolved to, so a branch moved between two reads cannot mix two heads.
        $commit = trim($head->output);

        if (1 !== preg_match(HighlightLog::COMMIT, $commit)) {
            return 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: git rev-parse gave no commit ID for HEAD';
        }

        $places = new HighlightLines($this->runner, $root)->placesFrom($commit);

        return is_string($places) ? $places : new HighlightOrder($places);
    }

    private function unreadableHistoryFinding(string $root, ProcessResult $head): ?string
    {
        if (!$head->succeeded()) {
            return HighlightLines::unreadableFinding($head);
        }

        return $this->shallowHistoryFinding($root);
    }

    // A shallow clone hides the commits that added the older fragments, which would quietly reorder them.
    private function shallowHistoryFinding(string $root): ?string
    {
        $shallow = $this->runner->git(['rev-parse', '--is-shallow-repository'], $root);

        if (!$shallow->succeeded()) {
            return HighlightLines::unreadableFinding($shallow);
        }

        return 'false' === trim($shallow->output) ? null : 'the history of '.HighlightFragments::DIRECTORY.'/ is shallow, so the order its fragments were merged in is unknown: fetch the full history (git fetch --unshallow)';
    }
}
