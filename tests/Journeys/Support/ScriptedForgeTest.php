<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ScriptedForge::class)]
#[UsesClass(TaskInstall::class)]
final class ScriptedForgeTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-scripted-forge-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    public function testOpeningAPushedBranchAnswersTheRecordedPullRequestAndKeepsWhatWasAsked(): void
    {
        $forge = new ScriptedForge($this->createStub(ChangeOpening::class), $this->folder);

        $opened = $forge->openOrUpdate($this->change(TaskInstall::PROJECT));

        self::assertEquals(new OpenedChange(new ChangeId(ScriptedForge::PULL_REQUEST), Opening::Created), $opened);
        self::assertSame([['head' => 'intakt/issue-7', 'base' => 'main', 'title' => 'Title', 'body' => 'Body']], ScriptedForge::requestsIn($this->folder));
    }

    public function testAProjectTheRecordingDoesNotHoldFailsWithoutARecordedRequest(): void
    {
        $forge = new ScriptedForge($this->createStub(ChangeOpening::class), $this->folder);

        try {
            $forge->openOrUpdate($this->change('beta'));
            self::fail('the unrecorded project was answered');
        } catch (LogicException $refused) {
            self::assertStringContainsString('beta', $refused->getMessage());
        }

        self::assertSame([], ScriptedForge::requestsIn($this->folder));
    }

    public function testTheBranchOfTheRecordedProjectIsNeverAnotherAccounts(): void
    {
        $inner = $this->createMock(ChangeOpening::class);
        $inner->expects(self::never())->method('refuseForeignChange');

        new ScriptedForge($inner, $this->folder)->refuseForeignChange($this->change(TaskInstall::PROJECT));
    }

    public function testWithoutAJourneyFolderEveryCallGoesToTheTestEnvironmentsOpener(): void
    {
        $change = $this->change('beta');
        $answer = new OpenedChange(new ChangeId('beta:intakt/issue-7'), Opening::Created);
        $inner = $this->createMock(ChangeOpening::class);
        $inner->expects(self::once())->method('refuseForeignChange')->with($change);
        $inner->expects(self::once())->method('openOrUpdate')->with($change)->willReturn($answer);

        $forge = new ScriptedForge($inner, '');
        $forge->refuseForeignChange($change);

        self::assertSame($answer, $forge->openOrUpdate($change));
    }

    private function change(string $project): ProposedChange
    {
        return new ProposedChange($project, 'intakt/issue-7', 'main', new ChangeText('Title', 'Body'));
    }
}
