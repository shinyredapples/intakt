<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PostedOwnerRequest;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\StatusPublication;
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

    public function testAPostedQuestionNamesTheHeadItWasAskedOn(): void
    {
        $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $this->question('protected_paths:one', '**Waiting for the owner** (head '.self::HEAD.")\n\nA question."));
        $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $this->question('protected_paths:two', 'An edited question.'));
        $answers = $this->github->publishedAnswers();

        self::assertSame([self::HEAD, null, null], array_map(static fn (string $decision): ?string => $answers->headAskedAbout(new ChangeId(self::PULL), $decision)?->hash, ['protected_paths:one', 'protected_paths:two', 'protected_paths:three']));
    }

    // Anyone who may comment can copy the marker, so only this App's own comment names a head.
    public function testAnotherAccountsCopyOfAQuestionNamesNoHead(): void
    {
        $copy = '**Waiting for the owner** (head '.self::HEAD.")\n\n<!-- intakt-owner-decision: protected_paths:one part 1 -->";
        $this->github->recorded['/repos/acme/widgets/issues/7/comments'] = json_encode([['body' => $copy, 'performed_via_github_app' => null], ['body' => $copy, 'performed_via_github_app' => ['id' => 54321]]], JSON_THROW_ON_ERROR);

        self::assertNull($this->github->publishedAnswers()->headAskedAbout(new ChangeId(self::PULL), 'protected_paths:one'));

        $this->github->recorded = [];
        $this->github->commentedBefore($copy);
        self::assertSame(self::HEAD, $this->github->publishedAnswers()->headAskedAbout(new ChangeId(self::PULL), 'protected_paths:one')?->hash);
    }

    public function testAPostedRequestNamesTheVerdictThatRaisedItAndOneAtTheEndIsPostedWithoutOne(): void
    {
        $raisedBy = hash('sha256', 'a verdict');
        $other = str_repeat('1', 40);
        $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $this->answer()->asking(new CommentBodies('A request.', 'Continued.'), $raisedBy));
        $this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), new PublishedVerdict(new CommitId($other), HeadStatus::Pending, 'Waiting for the owner.', null, new ReviewToken('request-at-the-end'), new CommentBodies('A request.')));
        $answers = $this->github->publishedAnswers();

        self::assertEquals([new PostedOwnerRequest($raisedBy), new PostedOwnerRequest(null), null], array_map(static fn (string $head): ?PostedOwnerRequest => $answers->requestPostedAbout(new ChangeId(self::PULL), new CommitId($head)), [self::HEAD, $other, str_repeat('2', 40)]));
    }

    public function testWithoutAnAppNoQuestionWasAsked(): void
    {
        $answers = $this->github->publishedAnswers(new GitHubForges(app: new GitHubAppSetting('', new NullLogger())));

        self::assertNull($answers->headAskedAbout(new ChangeId(self::PULL), 'protected_paths:one'));
        self::assertNull($answers->requestPostedAbout(new ChangeId(self::PULL), new CommitId(self::HEAD)));
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
    }

    private function question(string $decision, string $text): PublishedVerdict
    {
        return new PublishedVerdict(
            new CommitId(self::HEAD),
            HeadStatus::Pending,
            'Waiting for the owner.',
            null,
            new ReviewToken('ask-'.hash('sha256', $decision)),
            new CommentBodies($text),
            statusPublication: StatusPublication::Never,
            askedDecision: $decision,
        );
    }

    private function answer(): PublishedVerdict
    {
        $description = 'Review cycles used up (4 of 4); handed over to the Maintainer';

        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Error, $description, '**Review by Intakt** (head abcdef012345) '.$description, new ReviewToken('review-cycles-test'))->withoutRepeatingItsStatus();
    }
}
