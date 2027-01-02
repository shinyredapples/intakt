<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Closure;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

// Whether a head is git's own merge of main into the head before it and nothing else. Proven by the merge's tree and never by its message or its parents alone, because a conflict's resolution or an edit hidden in the merge was neither reviewed nor approved: docs/design/05-architecture/08-merge.md
final readonly class CleanMainMerges
{
    private const int GIT_SECONDS = 60;
    private const int NOT_AN_ANCESTOR = 1;

    // Because a merge attribute that is set picks git's own text merge, while merge.default, even "text", picks a driver the repository's config defines and git would run it.
    private const string BUILTIN_MERGE_ATTRIBUTES = __DIR__.'/builtin-merge.gitattributes';

    public function __construct(
        private HardenedGit $hardened = new HardenedGit(),
    ) {
    }

    // The head main was merged into, and null for any other head, because only that one's review and approval say everything about this one.
    /**
     * @throws ExceptionInterface
     * @throws RepositoryAttributesRefused
     */
    public function mergedHeadIn(string $repository, string $head, string $main): ?string
    {
        $commits = $this->commitAndParents($this->hardened->call($repository, 'rev-list', '--parents', '--max-count=1', $head));

        return $this->mergedHead($commits, $main, fn (string ...$arguments): GitCall => $this->hardened->call($repository, ...$arguments));
    }

    // Apart from mergedHeadIn(), because a project's mirror has no work tree and git must be told so.
    /**
     * @throws ExceptionInterface
     * @throws RepositoryAttributesRefused
     */
    public function mergedHeadInMirror(string $mirror, string $head, string $main): ?string
    {
        $commits = $this->commitAndParents($this->hardened->callInBareRepository($mirror, 'rev-list', '--parents', '--max-count=1', $head));

        return $this->mergedHead($commits, $main, fn (string ...$arguments): GitCall => $this->hardened->callInBareRepository($mirror, ...$arguments));
    }

    /**
     * @return list<string>
     *
     * @throws ExceptionInterface
     */
    private function commitAndParents(GitCall $call): array
    {
        return explode(' ', $this->output($call));
    }

    // The branch's side is the first parent, as "git merge main" on the branch writes it, and the other side must be a commit of main, because a merge of any other branch brings in work nobody saw.
    /**
     * @param list<string>                $commits
     * @param Closure(string...): GitCall $git
     *
     * @throws ExceptionInterface
     */
    private function mergedHead(array $commits, string $main, Closure $git): ?string
    {
        if (3 !== count($commits) || !$this->isOnMain($git('merge-base', '--is-ancestor', $commits[2], $main))) {
            return null;
        }

        $merged = $this->run($git('-c', 'core.attributesFile='.self::BUILTIN_MERGE_ATTRIBUTES, 'merge-tree', '--write-tree', '--no-messages', $commits[1], $commits[2]));

        return $merged->isSuccessful() && trim($merged->getOutput()) === $this->output($git('rev-parse', $commits[0].'^{tree}')) ? $commits[1] : null;
    }

    /**
     * @throws ExceptionInterface
     */
    private function output(GitCall $call): string
    {
        $process = $this->run($call);

        return $process->isSuccessful() ? trim($process->getOutput()) : throw new ProcessFailedException($process);
    }

    /**
     * @throws ExceptionInterface
     */
    private function isOnMain(GitCall $ancestry): bool
    {
        $process = $this->run($ancestry);

        return match ($process->getExitCode()) {
            0 => true,
            self::NOT_AN_ANCESTOR => false,
            default => throw new ProcessFailedException($process),
        };
    }

    /**
     * @throws ExceptionInterface
     */
    private function run(GitCall $call): Process
    {
        $process = new Process([...$call->command], $call->directory, [...$call->environment], timeout: self::GIT_SECONDS);
        $process->run();

        return $process;
    }
}
