<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Fiber;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use Intakt\Plugin\GitHubForge\Contract\InstallationToken;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\Installation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAppSetting;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnerAskMarker;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnerDecisionMarker;
use Intakt\Plugin\GitHubForge\Infrastructure\PostedComments;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RateLimitReadings;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictsWhileOpen;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Deliveries of one round's verdict as two workers meet them, so the forge is shown to leave one comment however their reads and posts interleave.
#[CoversClass(VerdictLocks::class)]
#[CoversClass(GitHubForge::class)]
#[CoversClass(VerdictsWhileOpen::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommentBodies::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ForgeWriteFailed::class)]
#[UsesClass(PublishedVerdict::class)]
#[UsesClass(ReviewToken::class)]
#[UsesClass(ReviewTextHoldsSecret::class)]
#[UsesClass(GitHubAppSetting::class)]
#[UsesClass(OwnerAskMarker::class)]
#[UsesClass(OwnerDecisionMarker::class)]
#[UsesClass(PostedComments::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(SecretScan::class)]
#[UsesClass(RateLimitReadings::class)]
#[UsesClass(InstallationToken::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(ExpectedInstallation::class)]
#[UsesClass(Installation::class)]
final class GitHubForgeVerdictDeliveriesTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string LISTING = '/issues/7/comments?';
    private const string POST_COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string POST_STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;

    private const string TOKEN = 'round-7-token-0123456789';

    private const string READ_PULL = '/repos/acme/widgets/pulls/7';
    private const string SKIPPED = 'The pull request {change} is {state}, so the verdict on {head} is not published.';

    private string $pull = '{"number":7,"state":"open","merged":false}';

    private BufferingLogger $log;

    /** @var list<string> */
    private array $posts = [];

    /** @var list<string> */
    private array $bodies = [];

    public function testTwoDeliveriesThatBothReachTheReadOfTheCommentsPostOneComment(): void
    {
        // The first delivery stops inside its read of the comments, so the second one starts while no comment is posted yet.
        $forge = $this->forge(static function (string $url): ResponseInterface {
            if (str_contains($url, self::LISTING)) {
                Fiber::suspend();
            }

            return str_contains($url, self::LISTING) ? new MockResponse('[]') : new MockResponse('{}', ['http_code' => 201]);
        });
        $first = new Fiber(fn () => $this->publish($forge, 'The verdict.'));
        $second = new Fiber(fn () => $this->publish($forge, 'The verdict.'));

        $first->start();
        $busy = $this->failureOf(static fn () => $second->start());
        $first->resume();

        self::assertSame('Another delivery is publishing this round\'s verdict.', $busy->getMessage());
        self::assertSame([self::POST_COMMENT, self::POST_STATUS], $this->posts);
    }

    public function testADeliveryWhosePostFailedLeavesTheRoundFreeForItsRetry(): void
    {
        $refused = false;
        $forge = $this->forge(static function (string $url) use (&$refused): ResponseInterface {
            $refuse = !$refused && str_contains($url, '/statuses/');
            $refused = $refused || $refuse;

            return new MockResponse('{}', ['http_code' => $refuse ? 502 : 201]);
        });
        $this->failureOf(fn () => $this->publish($forge, null));

        $this->publish($forge, null);

        self::assertSame([self::POST_STATUS, self::POST_STATUS], $this->posts);
    }

    public function testAnOwnerAskIsPostedPartByPartWithAMarkerEachAfterTheReviewCommentAndBeforeTheStatus(): void
    {
        $forge = $this->forgeWithoutComments();

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict()));

        self::assertSame([self::POST_COMMENT, self::POST_COMMENT, self::POST_COMMENT, self::POST_STATUS], $this->posts);
        self::assertSame([
            "The verdict.\n\n<!-- intakt-verdict: ".self::TOKEN.' -->',
            "Ask, part 1.\n\n".$this->askMarker(1),
            "Ask, part 2.\n\n".$this->askMarker(2),
        ], array_slice($this->bodies, 0, 3));
    }

    public function testAVerdictCommentAndAnOwnerAskPutAnotherProjectsReferenceInBackticks(): void
    {
        $ask = 'Approve the change symfony/ai#12 needs.';
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'Same cause as symfony/symfony#68358, see acme/widgets#3.', new ReviewToken(self::TOKEN), new CommentBodies($ask));

        self::assertTrue($this->forgeWithoutComments()->publishVerdict('widgets', new ChangeId(self::PULL), $verdict));

        self::assertSame([
            "Same cause as `symfony/symfony#68358`, see acme/widgets#3.\n\n<!-- intakt-verdict: ".self::TOKEN.' -->',
            "Approve the change `symfony/ai#12` needs.\n\n".$this->askMarker(1),
        ], array_slice($this->bodies, 0, 2));
    }

    public function testAStoredHandOverThatCannotBeRepairedLeavesOnlyItsStatusToPost(): void
    {
        $verdict = $this->unrepairableHandOver();
        $forge = $this->forgeThatListsAlreadyPosted([implode('', [...$verdict->comments()])."\n\n<!-- intakt-verdict: ".self::TOKEN.' -->']);

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict));

        self::assertSame([self::POST_STATUS], $this->posts);
    }

    public function testANewHandOverThatCannotBeRepairedFailsAndPostsNothing(): void
    {
        $forge = $this->forgeWithoutComments();

        $failed = $this->failureOf(fn () => $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->unrepairableHandOver()));

        self::assertStringStartsWith('The text could not be read for references to other projects, so it is not posted', $failed->getMessage());
        self::assertSame([], $this->posts);
    }

    public function testARetryWhoseReviewCommentIsPostedPostsOnlyTheAskPartsNotYetPosted(): void
    {
        $forge = $this->forgeThatListsAlreadyPosted(["The verdict.\n\n<!-- intakt-verdict: ".self::TOKEN.' -->', "Ask, part 1.\n\n".$this->askMarker(1)]);

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict()));

        self::assertSame([self::POST_COMMENT, self::POST_STATUS], $this->posts);
        self::assertSame("Ask, part 2.\n\n".$this->askMarker(2), $this->bodies[0]);
    }

    public function testARetryWhoseAskReadsDifferentlyFindsThePartTheEarlierTryPosted(): void
    {
        $forge = $this->forgeThatListsAlreadyPosted(["The verdict.\n\n<!-- intakt-verdict: ".self::TOKEN.' -->', "Another part 1.\n\n".$this->askMarker(1)]);

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict()));

        self::assertSame([self::POST_COMMENT, self::POST_STATUS], $this->posts);
        self::assertSame("Ask, part 2.\n\n".$this->askMarker(2), $this->bodies[0]);
    }

    public function testAnAskThatTheEarlierReleaseLeftHalfPostedInAnotherRoundGetsOnlyItsMissingPart(): void
    {
        $earlier = '**Waiting for the owner** (head '.self::HEAD.")\n\nProtected paths:\n- <code>bin/old</code>\n\n<!-- intakt-owner-ask: another-round ".hash('sha256', 'the earlier ask').' part 1 -->';
        $forge = $this->forgeThatListsAlreadyPosted([$earlier]);

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict()));

        self::assertSame(["The verdict.\n\n<!-- intakt-verdict: ".self::TOKEN.' -->', "Ask, part 2.\n\n".$this->askMarker(2)], array_slice($this->bodies, 0, 2));
        self::assertSame([self::POST_COMMENT, self::POST_COMMENT, self::POST_STATUS], $this->posts);
    }

    public function testAQuestionIsPostedOncePerDecisionWhateverHeadItNamesAndSetsNoStatus(): void
    {
        $forge = $this->forgeThatListsAlreadyPosted(["Asked on an older head.\n\n<!-- intakt-owner-decision: protected_paths:abc part 1 -->"]);

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->question('protected_paths:abc')));
        self::assertSame([], $this->posts);
        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->question('protected_paths:def')));

        self::assertSame([self::POST_COMMENT], $this->posts);
        self::assertSame("Question.\n\n<!-- intakt-owner-decision: protected_paths:def part 1 -->", $this->bodies[0]);
    }

    public function testAnotherAccountsCopyOfAQuestionsMarkerDoesNotStopTheQuestion(): void
    {
        $copy = '**Waiting for the owner** (head '.self::HEAD.")\n\n<!-- intakt-owner-decision: protected_paths:abc part 1 -->";
        $posted = json_encode([['body' => $copy, 'performed_via_github_app' => null], ['body' => $copy, 'performed_via_github_app' => ['id' => 54321]]], JSON_THROW_ON_ERROR);
        $forge = $this->forge(static fn (string $url): ResponseInterface => str_contains($url, self::LISTING) ? new MockResponse($posted) : new MockResponse('{}', ['http_code' => 201]));

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->question('protected_paths:abc')));

        self::assertSame(["Question.\n\n<!-- intakt-owner-decision: protected_paths:abc part 1 -->"], $this->bodies);
    }

    public function testAnotherAccountsCopyOfAnEarlierReleasesAskDoesNotStopTheRequest(): void
    {
        $copy = '**Waiting for the owner** (head '.self::HEAD.")\n\n<!-- intakt-owner-ask: another-round part 1 -->";
        $posted = json_encode([['body' => $copy, 'performed_via_github_app' => null], ['body' => $copy, 'performed_via_github_app' => ['id' => 54321]]], JSON_THROW_ON_ERROR);
        $forge = $this->forge(static fn (string $url): ResponseInterface => str_contains($url, self::LISTING) ? new MockResponse($posted) : new MockResponse('{}', ['http_code' => 201]));

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict()));

        self::assertSame("Ask, part 1.\n\n".$this->askMarker(1), $this->bodies[1]);
    }

    public function testAnOwnerAskWhoseSecretIsWrittenWithEntitiesPostsNothing(): void
    {
        $forge = $this->forgeWithoutComments();
        $escaped = '- <code>bin/sk&#95;live&#95;'.str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2).'</code>';
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies($escaped));

        try {
            $forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict);
            self::fail('An ask that renders a secret must not be posted.');
        } catch (ReviewTextHoldsSecret) {
        }

        self::assertSame([], $this->posts);
    }

    public function testAnOwnerAskWithEntitiesButNoSecretIsPosted(): void
    {
        $forge = $this->forgeWithoutComments();
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies('- <code>bin/a&#95;b&#60;c&#62;</code>'));

        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict));

        self::assertSame([self::POST_COMMENT, self::POST_COMMENT, self::POST_STATUS], $this->posts);
    }

    public function testAnOwnerAskThatHoldsASecretPostsNothing(): void
    {
        $forge = $this->forgeWithoutComments();
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies("The fixture holds a key:\nsk_live_".str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2)));

        try {
            $forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict);
            self::fail('An ask that holds a secret must not be posted.');
        } catch (ReviewTextHoldsSecret) {
        }

        self::assertSame([], $this->posts);
    }

    // In a code span, which GitHub shows as written, so neither the brackets nor an entity are markup there.
    /**
     * @return iterable<string, array{string}>
     */
    public static function secretsInACodeSpan(): iterable
    {
        $token = 'shpat_'.str_repeat('a1b2c3d4', 4);

        yield 'in angle brackets' => ['` It prints <'.$token.'> now. `'];
        yield 'after a lone angle bracket' => ['` It prints a<b and '.$token.' now. `'];
        yield 'right after an entity written out' => ['` It prints &#97;npm_'.str_repeat('a1B2c3D4e', 4).' now. `'];
    }

    #[DataProvider('secretsInACodeSpan')]
    public function testASecretInACodeSpanOfAnOwnerAskPostsNothing(string $quoted): void
    {
        $forge = $this->forgeWithoutComments();
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies("Their reason, quoted:\n> ".$quoted));

        try {
            $forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict);
            self::fail('An ask that shows a secret must not be posted.');
        } catch (ReviewTextHoldsSecret) {
        }

        self::assertSame([], $this->posts);
    }

    public function testAReferenceInACodeSpanOfAnOwnerAskIsPostedAsWritten(): void
    {
        $ask = "Their reason, quoted:\n> ``` See `x` and ``y``, @someone, https://example.invalid/x and symfony/ai#12. ```";
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies($ask));

        self::assertTrue($this->forgeWithoutComments()->publishVerdict('widgets', new ChangeId(self::PULL), $verdict));

        self::assertSame($ask."\n\n".$this->askMarker(1), $this->bodies[1]);
    }

    #[TestWith(['approve '])]
    #[TestWith(['changes '])]
    public function testAVerdictCommentThatIsAnOwnersDecisionPostsNoCommentAndNoStatus(string $command): void
    {
        $forge = $this->forgeWithoutComments();

        $refused = $this->failureOf(fn () => $this->publish($forge, $command.self::HEAD));

        self::assertStringStartsWith('The text is an owner\'s decision on a head', $refused->getMessage());
        self::assertSame([], $this->posts);
    }

    #[TestWith(['approve '])]
    #[TestWith(['changes '])]
    public function testALaterAskPartThatIsAnOwnersDecisionKeepsTheVerdictAndTheFirstPartFromBeingPosted(string $command): void
    {
        $forge = $this->forgeWithoutComments();
        $verdict = new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies('Ask, part 1.', $command.self::HEAD));

        $refused = $this->failureOf(static fn () => $forge->publishVerdict('widgets', new ChangeId(self::PULL), $verdict));

        self::assertStringStartsWith('The text is an owner\'s decision on a head', $refused->getMessage());
        self::assertSame([], $this->posts);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function closedPullRequests(): iterable
    {
        yield 'merged' => ['{"number":7,"state":"closed","merged":true}', 'merged'];
        yield 'closed without a merge' => ['{"number":7,"state":"closed","merged":false}', 'closed-unmerged'];
    }

    #[DataProvider('closedPullRequests')]
    public function testAVerdictOnAPullRequestClosedBeforeThePublicationPostsNothingAndIsLogged(string $pull, string $state): void
    {
        $this->pull = $pull;
        $forge = $this->forgeWithoutComments();

        $published = $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict());

        self::assertFalse($published);
        self::assertSame([], $this->posts);
        self::assertSame([['info', self::SKIPPED, ['change' => self::PULL, 'state' => $state, 'head' => self::HEAD]]], $this->log->cleanLogs());
    }

    // The merge lands while the comments are read, after the lock is taken, so only a state read after the comments sees it.
    public function testAPullRequestMergedWhileItsCommentsAreReadGetsNoVerdictCommentOrStatus(): void
    {
        $forge = $this->forge(function (string $url): ResponseInterface {
            if (str_contains($url, self::LISTING)) {
                $this->pull = '{"number":7,"state":"closed","merged":true}';

                return new MockResponse('[]');
            }

            return new MockResponse('{}', ['http_code' => 201]);
        });

        $published = $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->askingVerdict());

        self::assertFalse($published);
        self::assertSame([], $this->posts);
        self::assertSame([['info', self::SKIPPED, ['change' => self::PULL, 'state' => 'merged', 'head' => self::HEAD]]], $this->log->cleanLogs());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadablePullRequests(): iterable
    {
        yield 'another pull request' => ['{"number":8,"state":"closed","merged":true}'];
        yield 'an unknown state' => ['{"number":7,"state":"draft","merged":false}'];
        yield 'a list' => ['[]'];
    }

    #[DataProvider('unreadablePullRequests')]
    public function testAVerdictWhosePullRequestAnswersNoKnownStateFailsAsAWriteAndPostsNothing(string $pull): void
    {
        $this->pull = $pull;
        $forge = $this->forgeWithoutComments();

        $failure = $this->failureOf(fn () => $this->publish($forge, 'The verdict.'));

        self::assertStringStartsWith('The pull request could not be read before the verdict: GitHub answered', $failure->getMessage());
        self::assertSame([], $this->posts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pullRequestsWithoutACommitHash(): iterable
    {
        yield 'no head' => ['{"number":7,"state":"open","merged":false}'];
        yield 'a head that is no object' => ['{"number":7,"state":"open","merged":false,"head":"feat/thing"}'];
        yield 'a head without a hash' => ['{"number":7,"state":"open","merged":false,"head":{"ref":"feat/thing"}}'];
        yield 'a hash that is no string' => ['{"number":7,"state":"open","merged":false,"head":{"sha":7}}'];
        yield 'a short hash' => ['{"number":7,"state":"open","merged":false,"head":{"sha":"1111111"}}'];
        yield 'a hash with a line break' => ['{"number":7,"state":"open","merged":false,"head":{"sha":"1111111111111111111111111111111111111111\n"}}'];
    }

    #[DataProvider('pullRequestsWithoutACommitHash')]
    public function testAnAnswerForTheCurrentHeadWhosePullRequestNamesNoCommitHashFailsAsAWriteAndPostsNothing(string $pull): void
    {
        $this->pull = $pull;
        $forge = $this->forgeWithoutComments();

        $failure = $this->failureOf(fn () => $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->currentHeadVerdict()));

        self::assertSame('The pull request could not be read before the verdict: GitHub answered the read of pull request #7 without a commit hash of its head.', $failure->getMessage());
        self::assertSame([], $this->posts);
    }

    public function testAnAnswerForTheCurrentHeadOnAPullRequestThatMovedPostsNothingAndIsLogged(): void
    {
        $this->pull = '{"number":7,"state":"open","merged":false,"head":{"sha":"2222222222222222222222222222222222222222"}}';
        $forge = $this->forgeWithoutComments();

        $published = $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->currentHeadVerdict());

        self::assertSame([false, []], [$published, $this->posts]);
        self::assertSame([['info', 'The pull request {change} no longer stands at {head}, so the answer on it is not published.', ['change' => self::PULL, 'head' => self::HEAD]]], $this->log->cleanLogs());
    }

    public function testAnAnswerForTheCurrentHeadOnAPullRequestStandingAtItIsPosted(): void
    {
        $this->pull = '{"number":7,"state":"open","merged":false,"head":{"sha":"'.self::HEAD.'"}}';
        $forge = $this->forgeWithoutComments();

        $published = $forge->publishVerdict('widgets', new ChangeId(self::PULL), $this->currentHeadVerdict());

        self::assertSame([true, [self::POST_COMMENT, self::POST_STATUS]], [$published, $this->posts]);
    }

    protected function setUp(): void
    {
        $this->log = new BufferingLogger();
    }

    private function forgeWithoutComments(): GitHubForge
    {
        return $this->forge(static fn (string $url): ResponseInterface => str_contains($url, self::LISTING) ? new MockResponse('[]') : new MockResponse('{}', ['http_code' => 201]));
    }

    private function unrepairableHandOver(): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Error, 'The description.', UnrepairableReference::text(), new ReviewToken(self::TOKEN))->withoutRepeatingItsStatus();
    }

    private function currentHeadVerdict(): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Error, 'The description.', 'The answer.', new ReviewToken(self::TOKEN))->onlyWhileCurrent();
    }

    private function askingVerdict(): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Pending, 'The description.', 'The verdict.', new ReviewToken(self::TOKEN), new CommentBodies('Ask, part 1.', 'Ask, part 2.'));
    }

    private function askMarker(int $part): string
    {
        return '<!-- intakt-owner-ask: '.self::HEAD.' part '.$part.' -->';
    }

    /**
     * @param list<string> $bodies
     */
    private function forgeThatListsAlreadyPosted(array $bodies): GitHubForge
    {
        $posted = json_encode(array_map(static fn (string $body): array => ['body' => $body, 'performed_via_github_app' => ['id' => 12345]], $bodies), JSON_THROW_ON_ERROR);

        return $this->forge(static fn (string $url): ResponseInterface => str_contains($url, self::LISTING) ? new MockResponse($posted) : new MockResponse('{"statuses":[]}', ['http_code' => 201]));
    }

    private function question(string $decision): PublishedVerdict
    {
        return new PublishedVerdict(
            new CommitId(self::HEAD),
            HeadStatus::Pending,
            'Waiting for the owner.',
            null,
            new ReviewToken(self::TOKEN),
            new CommentBodies('Question.'),
            statusPublication: StatusPublication::Never,
            askedDecision: $decision,
        );
    }

    /**
     * @param Closure(string): ResponseInterface $answer
     */
    private function forge(Closure $answer): GitHubForge
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        // Retrying as the scoped client is in the container, because a write's `max_retries` option needs it.
        $http = new RetryableHttpClient(new MockHttpClient(function (string $method, string $url, array $options) use ($answer): ResponseInterface {
            if ('POST' === $method) {
                $this->posts[] = $method.' '.$url;
                $this->bodies[] = $this->commentBodyOf($options);
            }

            return str_ends_with($url, self::READ_PULL) ? new MockResponse($this->pull) : $answer($url);
        }, 'https://api.github.com'), new GenericRetryStrategy(delayMs: 0), 2);

        $calls = new GitHubCalls($http, $readings, $tokens);
        $checked = new CheckedInstallationTokens($readBack, $tokens);

        return new GitHubForges()->loggingVerdictsTo($this->log)->over($calls, $checked);
    }

    private function publish(GitHubForge $forge, ?string $comment): void
    {
        $status = null === $comment ? HeadStatus::Error : HeadStatus::Success;
        self::assertTrue($forge->publishVerdict('widgets', new ChangeId(self::PULL), new PublishedVerdict(new CommitId(self::HEAD), $status, 'The description.', $comment, new ReviewToken(self::TOKEN))));
    }

    private function failureOf(Closure $delivery): ForgeWriteFailed
    {
        try {
            $delivery();
        } catch (ForgeWriteFailed $failure) {
            return $failure;
        }

        self::fail('The delivery must fail.');
    }

    /**
     * @param array<mixed> $options
     */
    private function commentBodyOf(array $options): string
    {
        $sent = is_string($options['body'] ?? null) ? json_decode($options['body'], true) : null;

        return is_array($sent) && is_string($sent['body'] ?? null) ? $sent['body'] : '';
    }
}
