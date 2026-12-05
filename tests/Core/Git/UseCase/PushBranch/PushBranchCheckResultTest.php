<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Plugin\Forge\Contract\ChangeText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushBranch::class)]
#[UsesClass(PushRecords::class)]
#[UsesClass(BranchGit::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(SignedCommits::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(CommitObject::class)]
#[UsesClass(BranchPushRequest::class)]
#[UsesClass(PushedBranch::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(AcceptedHandBack::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(HeadCheckResult::class)]
#[UsesClass(PassedGates::class)]
final class PushBranchCheckResultTest extends TestCase
{
    private PushScenario $scenario;

    public function testThePushedSignedHeadCarriesTheCheckResultOfTheCheckedHead(): void
    {
        $result = new HeadCheckResult(CheckVerdict::Passed, 42000, new PassedGates('cs', 'phpstan'), 12);
        $this->scenario->checks->record($this->scenario->head, $result);

        $pushed = $this->scenario->push()->push($this->scenario->request());

        self::assertInstanceOf(PushedBranch::class, $pushed);
        self::assertNotSame($this->scenario->head, $pushed->head);
        self::assertEquals($result, $this->scenario->checks->ofHead($pushed->head));
    }

    public function testAHeadPushedWithoutACheckResultHasNone(): void
    {
        $pushed = $this->scenario->push()->push($this->scenario->request());

        self::assertInstanceOf(PushedBranch::class, $pushed);
        self::assertNull($this->scenario->checks->ofHead($pushed->head));
    }

    public function testANewerHeadDoesNotGetTheCheckResultOfAnEarlierHead(): void
    {
        $this->scenario->checks->record($this->scenario->head, new HeadCheckResult(CheckVerdict::Passed, 42000, null, null));
        $push = $this->scenario->push();
        $first = $push->push($this->scenario->request());
        self::assertInstanceOf(PushedBranch::class, $first);

        $next = $this->scenario->commitOnTheBranch('e.txt', "four\n");
        $second = $push->push($this->scenario->withText($this->scenario->request($first->head, $next), new ChangeText('Second build', 'Evidence of the second build.')));

        self::assertInstanceOf(PushedBranch::class, $second);
        self::assertNull($this->scenario->checks->ofHead($second->head));
    }

    protected function setUp(): void
    {
        $this->scenario = new PushScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
    }
}
