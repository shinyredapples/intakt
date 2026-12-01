<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GateResult;
use Intakt\Gates\GatesCache;
use Intakt\Gates\GitCall;
use Intakt\Gates\HardenedGitCall;
use Intakt\Gates\Mode;
use Intakt\Gates\PhpFileSelection;
use Intakt\Gates\PhpFilesGate;
use Intakt\Gates\PhpFilesToolGate;
use Intakt\Gates\ProcessQueue;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\RectorGate;
use Intakt\Gates\RectorPathPatterns;
use Intakt\Gates\RectorPathsFile;
use Intakt\Gates\Scope;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

// Because Rector expands the gate's patterns only after its configuration is loaded, a change made at the end of the configuration always lands between the two.
#[CoversClass(RectorGate::class)]
#[CoversClass(RectorPathPatterns::class)]
#[CoversClass(PhpFilesToolGate::class)]
#[UsesClass(RectorPathsFile::class)]
#[UsesClass(GatesCache::class)]
#[UsesClass(PhpFilesGate::class)]
#[UsesClass(PhpFileSelection::class)]
#[UsesClass(GateResult::class)]
#[UsesClass(Workspace::class)]
#[UsesClass(Scope::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(ProcessQueue::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGitCall::class)]
final class RectorTreeChangeTest extends SandboxTestCase
{
    private const string CHANGED = 'the tree changed while rector ran';

    public function testATreeThatStaysTheSamePasses(): void
    {
        self::assertSame([], $this->findingsWhen(''));
    }

    public function testASelectedFileThatDisappearsAfterFoldingFailsTheGate(): void
    {
        $findings = $this->findingsWhen('is_file("src/B.php") && unlink("src/B.php");');

        self::assertCount(1, $findings);
        self::assertStringStartsWith(self::CHANGED, $findings[0]);
        self::assertStringEndsWith(': src/B.php, src/*.php', $findings[0]);
    }

    public function testAnUnselectedFileThatAppearsAfterFoldingFailsTheGate(): void
    {
        $findings = $this->findingsWhen('file_put_contents("src/Late.php", "<?php\n\ndeclare(strict_types=1);\n// text of the file\n");');

        self::assertCount(1, $findings);
        self::assertStringStartsWith(self::CHANGED, $findings[0]);
        self::assertStringEndsWith(': src/*.php', $findings[0]);
    }

    public function testAFolderEndingInPhpThatAppearsAfterFoldingFailsTheGate(): void
    {
        $findings = $this->findingsWhen('is_dir("src/late.php") || mkdir("src/late.php"); file_put_contents("src/late.php/Inside.php", "<?php\n\ndeclare(strict_types=1);\n");');

        self::assertCount(1, $findings);
        self::assertStringStartsWith(self::CHANGED, $findings[0]);
        self::assertStringEndsWith(': src/*.php', $findings[0]);
    }

    public function testAFindingOfRectorStaysNextToTheChange(): void
    {
        $findings = $this->findingsWhen('is_file("src/B.php") && unlink("src/B.php");', (string) file_get_contents(__DIR__.'/Fixtures/dead-code/src/Report.php.fixture'));

        self::assertCount(2, $findings);
        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $findings[0]);
        self::assertStringStartsWith(self::CHANGED, $findings[1]);
    }

    /**
     * @return list<string>
     */
    private function findingsWhen(string $change, ?string $report = null): array
    {
        $sandbox = $this->emptySandbox();

        foreach (['A', 'B', 'C'] as $name) {
            $sandbox->write('tree/src/'.$name.'.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nfinal class {$name}\n{\n}\n");
        }

        if (null !== $report) {
            $sandbox->write('tree/src/Report.php', $report);
        }

        $home = dirname(__DIR__, 2);
        $sandbox->write('home/config/gates/rector.php', '<?php $config = require '.var_export($home.'/config/gates/rector.php', true).'; '.$change.' return $config;');
        $sandbox->write('home/vendor/bin/rector', '');
        unlink($sandbox->root.'/home/vendor/bin/rector');
        symlink($home.'/vendor/bin/rector', $sandbox->root.'/home/vendor/bin/rector');

        return new RectorGate()->run(new Workspace($sandbox->root.'/tree', $sandbox->root.'/home', Mode::Full, null))->findings;
    }
}
