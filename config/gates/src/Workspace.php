<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class Workspace
{
    private const array DEFAULT_BASES = ['origin/main', 'main'];
    public const array GATE_DEFINITIONS = ['config/gates/', 'bin/check', 'composer.json', 'composer.lock', 'phpunit.dist.xml', 'phpunit.gates.xml'];
    private const array HARDENED_GIT = [
        'src/Core/Git/Contract/GitCall.php',
        'src/Core/Git/Contract/GitCommand.php',
        'src/Core/Git/Contract/GitEnvironment.php',
        'src/Core/Git/Contract/HardenedGit.php',
        'src/Core/Git/Contract/RepositoryAttributesRefused.php',
        'src/Core/Git/Contract/WorkTreeInBareRepository.php',
    ];
    // Because the gate tests also read these: the CI image and workflows, the showcase script, the forge's copy of the hardened git call with the classes it uses (not all of src/Core/Git/, because the second pass takes minutes and WorkspaceTest finds a class missing here) and only the executables the gate tests or gates read or run, so an edit to another script skips the pass (WorkspaceTest fails when gate code names a script missing here).
    public const array GATE_TEST_INPUTS = ['tests/Gates/', '.github/', 'docs/showcase/', 'bin/check-result', 'bin/console', 'bin/highlights', 'bin/instance', 'bin/probe', ...self::HARDENED_GIT];
    // Because a service removed in configuration alone leaves its callers unchanged, a change to what builds the container analyses every PHP file: the kernel, `config/` and the `services.yaml` files it imports from `tests/`.
    private const array CONTAINER_CONFIGURATION = ['config/', 'src/Kernel.php'];
    private const string IMPORTED_SERVICES = '/services.yaml';
    private const string SCRIPTS = 'bin/';
    // Because main runs the pass for every `bin/` change, an edit to a script no gate test uses skips it only beside paths whose checks run on every check anyway (#5247, outside review of round 6): the README and the direct pages of the two prose folders with their docs lists, which the docs gate reads, and the direct page tests, which the ordinary PHPUnit pass runs. Any other path beside it runs the pass. Review this list whenever the gate tests change.
    public const string COMPANIONS = '~^(?:README\.md|docs/(?:architecture|reference)/[^/]+\.md|ratchet/docs/docs/(?:architecture|reference)/[^/]+\.md\.json|tests/JourneyPage/[^/]+\.php)\z~';

    private Scope $scope;

    public function __construct(
        public string $root,
        private string $home,
        private Mode $mode,
        private ?string $requestedBase,
        private ProcessRunner $runner = new ProcessRunner(),
    ) {
        $this->scope = new Scope($root, $runner);
    }

    public function tool(string $name): string
    {
        return $this->home.'/vendor/bin/'.$name;
    }

    public function instance(): string
    {
        return $this->home.'/bin/instance';
    }

    public function autoload(): string
    {
        return $this->home.'/vendor/autoload.php';
    }

    public function console(): string
    {
        return $this->home.'/bin/console';
    }

    public function config(string $file): string
    {
        return $this->home.'/config/gates/'.$file;
    }

    public function hasGit(): bool
    {
        return file_exists($this->root.'/.git');
    }

    public function hasTool(string $name): bool
    {
        return is_file($this->tool($name));
    }

    // Because a gate that tells its tool whether it sees only some files must take that answer from the list it passes, not from a second read of a tree that may have changed in between.
    public function phpFileSelection(): PhpFileSelection
    {
        if (Mode::ChangedFilesOnly !== $this->mode) {
            return PhpFileSelection::everyFile($this->allPhpFilesOrFail());
        }

        $mergeBase = $this->mergeBase();

        if (null === $mergeBase) {
            throw new ScopeFailure('no base branch found, pass --base=<ref>');
        }

        if ($this->changesWhatEveryPhpFileDependsOn($mergeBase)) {
            return PhpFileSelection::everyFile($this->allPhpFilesOrFail());
        }

        return PhpFileSelection::of($this->scope->changedPhpFiles($mergeBase), $this->scope->allPhpFiles());
    }

    /**
     * @return list<string>
     */
    public function repositoryFiles(): array
    {
        return $this->scope->repositoryFiles();
    }

    /**
     * @return list<string>
     */
    public function untrackedPaths(): array
    {
        return $this->scope->untrackedPaths();
    }

    public function isPhpFileInScope(string $path): bool
    {
        return $this->scope->includes($path);
    }

    public function isFast(): bool
    {
        return Mode::ChangedFilesOnly === $this->mode;
    }

    public function changesGateTests(): bool
    {
        $mergeBase = $this->mergeBase();

        // Because without a base, or on the base itself (a push to main), the change is the whole tree.
        if (null === $mergeBase || $this->isHead($mergeBase)) {
            return true;
        }

        // Because reading the changed paths hashes every tracked file, the three questions share one read.
        $paths = $this->scope->changedPaths($mergeBase);

        return self::changesAnyOf($paths, [...self::GATE_DEFINITIONS, ...self::GATE_TEST_INPUTS]) || $this->changesScriptListing($mergeBase, $paths) || self::changesAScriptBesideOtherWork($paths);
    }

    public function baseTip(): ?string
    {
        foreach ($this->candidateBases() as $base) {
            $result = $this->git(['rev-parse', '--verify', '--quiet', $base.'^{commit}']);

            if ($result->succeeded()) {
                return trim($result->output);
            }
        }

        return null;
    }

    public function mergeBase(): ?string
    {
        foreach ($this->candidateBases() as $base) {
            $result = $this->git(['merge-base', $base, 'HEAD']);

            if ($result->succeeded()) {
                return trim($result->output);
            }
        }

        return null;
    }

    /**
     * @param list<string> $arguments
     */
    public function git(array $arguments): ProcessResult
    {
        return $this->runner->git($arguments, $this->root);
    }

    /**
     * @param list<string> $arguments
     */
    public function gitWithPathspecMagic(array $arguments): ProcessResult
    {
        return $this->runner->gitWithPathspecMagic($arguments, $this->root);
    }

    /**
     * @param list<string>                $command
     * @param array<string, string|false> $environment
     */
    public function command(array $command, array $environment = []): ProcessResult
    {
        return $this->runner->run($command, $this->root, $environment);
    }

    /**
     * @param list<string> $command
     */
    public function containedCommand(array $command, int|float $seconds): ProcessResult
    {
        return $this->runner->runWithin($command, $this->root, $seconds);
    }

    /**
     * @template Name of array-key
     *
     * @param array<Name, array{list<string>, array<string, string|false>}> $commands
     *
     * @return array<Name, ProcessResult>
     */
    public function commandsConcurrently(array $commands): array
    {
        return $this->runner->runConcurrently($commands, $this->root);
    }

    /**
     * @return non-empty-list<string>
     */
    private function allPhpFilesOrFail(): array
    {
        $files = $this->scope->allPhpFiles();

        if ([] === $files) {
            throw new ScopeFailure('no PHP files found in the tree');
        }

        return $files;
    }

    private function changesWhatEveryPhpFileDependsOn(string $mergeBase): bool
    {
        return self::changesAnyOf($this->scope->changedPaths($mergeBase), [...self::GATE_DEFINITIONS, ...self::CONTAINER_CONFIGURATION]) || $this->changesImportedServices($mergeBase);
    }

    private function changesImportedServices(string $mergeBase): bool
    {
        return array_any($this->scope->changedPaths($mergeBase), static fn (string $path): bool => str_starts_with($path, 'tests/') && str_ends_with($path, self::IMPORTED_SERVICES));
    }

    private function isHead(string $commit): bool
    {
        $head = $this->git(['rev-parse', '--verify', '--quiet', 'HEAD^{commit}']);

        return $head->succeeded() && trim($head->output) === $commit;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $entries
     */
    private static function changesAnyOf(array $paths, array $entries): bool
    {
        foreach ($paths as $path) {
            foreach ($entries as $entry) {
                if (self::matches($path, $entry)) {
                    return true;
                }
            }
        }

        return false;
    }

    // Because script names share beginnings (`bin/check` and `bin/check-result`), a listed script matches only itself; a folder and every other entry match as a prefix, as before.
    private static function matches(string $path, string $entry): bool
    {
        if (str_starts_with($entry, self::SCRIPTS) && !str_ends_with($entry, '/')) {
            return $path === $entry;
        }

        return str_starts_with($path, $entry);
    }

    // Because the gate tests read which files exist in `bin/` (decision 1 of #5247), a script missing at the base or in the tree (added, deleted, or either side of a rename) runs the pass; an edit to one present on both sides does not.
    /**
     * @param list<string> $paths
     */
    private function changesScriptListing(string $mergeBase, array $paths): bool
    {
        $scripts = array_filter($paths, static fn (string $path): bool => str_starts_with($path, self::SCRIPTS));

        if ([] === $scripts) {
            return false;
        }

        $atBase = $this->git(['ls-tree', '-r', '--name-only', '-z', $mergeBase, '--', self::SCRIPTS]);

        // Because a listing that cannot be read cannot show a script is unchanged, it runs the pass.
        if (!$atBase->succeeded()) {
            return true;
        }

        $onBase = explode("\0", $atBase->output);

        return array_any($scripts, fn (string $path): bool => !in_array($path, $onBase, true) || !file_exists($this->root.'/'.$path));
    }

    // Because main ran the pass for a script edit beside any other change, such a mix keeps it unless every other path is a companion (see COMPANIONS).
    /**
     * @param list<string> $paths
     */
    private static function changesAScriptBesideOtherWork(array $paths): bool
    {
        if (!array_any($paths, static fn (string $path): bool => str_starts_with($path, self::SCRIPTS))) {
            return false;
        }

        return array_any($paths, static fn (string $path): bool => !str_starts_with($path, self::SCRIPTS) && 1 !== preg_match(self::COMPANIONS, $path));
    }

    /**
     * @return list<string>
     */
    private function candidateBases(): array
    {
        return null === $this->requestedBase ? self::DEFAULT_BASES : [$this->requestedBase];
    }
}
