<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAppSetting;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(GitHubPublishedAnswers::class)]
final class GitHubPublishedAnswersTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';

    private ScriptedGitHub $github;

    public function testAnAnswerWithNothingPostedIsNotPublished(): void
    {
        self::assertFalse($this->github->publishedAnswers()->arePublished(new ChangeId(self::PULL), $this->answer()));
    }

    public function testAnAnswerWhoseCommentIsPostedButWhoseStatusIsMissingIsNotPublished(): void
    {
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $this->answer());
            self::fail('A refused status must fail the publication.');
        } catch (ForgeWriteFailed) {
        }

        self::assertFalse($this->github->publishedAnswers()->arePublished(new ChangeId(self::PULL), $this->answer()));
    }

    public function testAnAnswerTheForgePublishedIsPublishedWithoutAnotherWrite(): void
    {
        $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $this->answer());
        $writes = count($this->github->writes);

        self::assertTrue($this->github->publishedAnswers()->arePublished(new ChangeId(self::PULL), $this->answer()));
        self::assertCount($writes, $this->github->writes);
    }

    public function testWithoutAnAppThereIsNothingToCatchUp(): void
    {
        $answers = $this->github->publishedAnswers(new GitHubForges(app: new GitHubAppSetting('', new NullLogger())));

        self::assertTrue($answers->arePublished(new ChangeId(self::PULL), $this->answer()));
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
    }

    private function answer(): PublishedVerdict
    {
        $description = 'Review cycles used up (4 of 4); handed over to the Maintainer';

        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Error, $description, '**Review by Intakt** (head abcdef012345) '.$description, new ReviewToken('review-cycles-test'))->withoutRepeatingItsStatus();
    }
}
