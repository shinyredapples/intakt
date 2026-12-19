<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\PublishedStatuses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PublishedStatuses::class)]
#[CoversClass(StatusPublication::class)]
#[UsesClass(GitHubForge::class)]
#[UsesClass(PublishedVerdict::class)]
final class PublishedStatusesTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string LINE = 'Review cycles used up (4 of 4); handed over to the Maintainer';
    private const string STATUS = 'POST https://api.github.com/repos/acme/widgets/statuses/'.self::HEAD;
    private const string COMMENT = 'POST https://api.github.com/repos/acme/widgets/issues/7/comments';

    private ScriptedGitHub $github;

    public function testAMatchingStatusListedAfterTheFirstHundredStopsTheStatusWrite(): void
    {
        $this->github->standingStatuses = [...array_map(static fn (int $n): array => ['state' => 'success', 'context' => 'ci/job-'.$n, 'description' => 'Passed'], range(1, 100)), $this->matching()];

        $this->publish($this->verdict()->withoutRepeatingItsStatus());

        self::assertSame([self::COMMENT], $this->github->stored);
    }

    /**
     * @param array<string, string> $standing
     */
    #[DataProvider('statusesThatDoNotMatch')]
    public function testAStatusThatDiffersInContextStateOrDescriptionIsWrittenAgain(array $standing): void
    {
        $this->github->standingStatuses = [$standing];

        $this->publish($this->verdict()->withoutRepeatingItsStatus());

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function statusesThatDoNotMatch(): iterable
    {
        yield 'another context' => [['state' => 'error', 'context' => 'ci/build', 'description' => self::LINE]];
        yield 'another state' => [['state' => 'failure', 'context' => 'intakt/review', 'description' => self::LINE]];
        yield 'another description' => [['state' => 'error', 'context' => 'intakt/review', 'description' => 'Review cycles used up (3 of 3); handed over to the Maintainer']];
    }

    public function testAnEmptyStatusListLetsTheFirstStatusThrough(): void
    {
        $this->publish($this->verdict()->withoutRepeatingItsStatus());

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    #[DataProvider('unreadableStatusLists')]
    public function testAnUnreadableStatusListFailsTheReadAndWritesNothing(string $answer): void
    {
        $this->github->statusAnswer = $answer;

        $this->expectException(ForgeReadFailed::class);
        try {
            $this->publish($this->verdict()->withoutRepeatingItsStatus());
        } finally {
            self::assertSame([], $this->github->writes);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableStatusLists(): iterable
    {
        yield 'not JSON' => ['{"statuses": ['];
        yield 'no statuses' => ['{"state":"pending"}'];
        yield 'a list in place of the answer' => ['[]'];
        yield 'an empty object in place of the list' => ['{"statuses":{}}'];
        yield 'an object in place of the list' => ['{"statuses":{"0":{"state":"error","context":"intakt/review","description":"'.self::LINE.'"}}}'];
        yield 'a null row' => ['{"statuses":[null]}'];
        yield 'a list as a row' => ['{"statuses":[[]]}'];
        yield 'a null row after a match' => ['{"statuses":[{"state":"error","context":"intakt/review","description":"'.self::LINE.'"},null]}'];
    }

    public function testAnUnreadablePageAfterAMatchingOneFailsTheReadAndWritesNothing(): void
    {
        $this->github->standingStatuses = [$this->matching(), ...array_map(static fn (int $n): array => ['state' => 'success', 'context' => 'ci/job-'.$n, 'description' => 'Passed'], range(1, 100))];
        $this->github->statusPageAnswers = [2 => '{"statuses":[null]}'];

        $this->expectException(ForgeReadFailed::class);
        try {
            $this->publish($this->verdict()->withoutRepeatingItsStatus());
        } finally {
            self::assertSame([], $this->github->writes);
        }
    }

    public function testAVerdictThatRepeatsItsStatusPostsItThoughTheHeadShowsIt(): void
    {
        $this->github->standingStatuses = [$this->matching()];
        $this->github->statusAnswer = '{"statuses":[null]}';

        $this->publish($this->verdict());

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
    }

    /**
     * @return array<string, string>
     */
    private function matching(): array
    {
        return ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE];
    }

    private function verdict(): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Error, self::LINE, '**Review by Intakt** (head abcdef012345) '.self::LINE, new ReviewToken('review-cycles-test'));
    }

    private function publish(PublishedVerdict $verdict): void
    {
        self::assertTrue($this->github->forge()->publishVerdict('alpha', new ChangeId(self::PULL), $verdict));
    }
}
