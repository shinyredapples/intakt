<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\FullReport;
use Intakt\Gates\Options;
use Intakt\Gates\PassedTree;
use Intakt\Gates\TreeFingerprint;
use Symfony\Component\Clock\MockClock;

// Because each case builds and fingerprints a repository of its own, the cases are split by theme into files of their own, which the test workers run side by side.
abstract class PassedTreeTestCase extends SandboxTestCase
{
    protected const array ENVIRONMENT = ['PATH' => '/usr/bin:/bin'];

    /**
     * @return array{Sandbox, Sandbox}
     */
    final protected function checkedTreeAndHome(): array
    {
        $root = $this->emptySandbox();
        $root->startRepository();
        $root->write('README.md', "base\n");
        $root->write('.gitignore', "/var/\n/.phpunit.cache/\n/config/reference.php\n/config/schema.json\n");
        $root->commitAll('feat: start');
        mkdir($root->root.'/'.FullReport::FOLDER, 0o777, true);

        return [$root, $this->home()];
    }

    final protected static function track(Sandbox $root, string $path): void
    {
        $root->write($path, "clean\n");
        $root->git('add', '--force', $path);
        $root->commitAll('docs: track a file');
    }

    final protected static function leaveVarIn(Sandbox $root): void
    {
        $root->write('.gitignore', '/'.FullReport::FOLDER."/\n");
        $root->commitAll('chore: ignore only the folder of the check');
        $root->write('var/notes.md', "clean\n");
    }

    final protected static function makeShallow(Sandbox $root): void
    {
        $root->write('.git/shallow', trim($root->git('rev-parse', 'HEAD')->output)."\n");
    }

    final protected function pass(Sandbox $root, Sandbox $home, string ...$arguments): void
    {
        self::assertTrue($this->tree($root, $home, ...$arguments)->recordPass());
    }

    final protected function tree(Sandbox $root, Sandbox $home, string ...$arguments): PassedTree
    {
        return PassedTree::before($this->fingerprint($root, $home, ...$arguments), $this->settledClock());
    }

    final protected function fingerprint(Sandbox $root, Sandbox $home, string ...$arguments): TreeFingerprint
    {
        return new TreeFingerprint($root->root, $home->root, Options::fromArguments(array_values($arguments)), self::ENVIRONMENT);
    }

    // Because a file written in the second a run starts records no pass, the tests that want one start their run an hour after their files were written.
    final protected function settledClock(): MockClock
    {
        return new MockClock('+1 hour');
    }

    final protected function home(): Sandbox
    {
        $home = $this->emptySandbox();
        $home->write('bin/check', "#!/usr/bin/env php\n<?php\n");
        $home->write('config/gates/src/Gate.php', "<?php\n");
        $home->write('composer.lock', "{\"packages\":[]}\n");

        return $home;
    }
}
