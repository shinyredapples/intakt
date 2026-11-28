<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueReopenings;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IssueReopenings::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(GitHubMoments::class)]
final class IssueReopeningsTest extends TestCase
{
    private const string MOMENT = '2026-11-25T10:00:00Z';
    private const string PATH = '/repos/acme/widget';

    public function testAReopeningLaterThanTheMomentIsOneAfterIt(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'closed', 'created_at' => '2026-11-25T10:00:00Z'], ['event' => 'reopened', 'created_at' => '2026-11-25T10:00:01Z']];

        self::assertTrue($this->hasOneAfter($issue));
        self::assertSame(['GET https://api.github.com/repos/acme/widget/issues/7/events?per_page=100&page=1'], $issue->requests);
    }

    public function testAReopeningListedAfterACloseInTheSecondOfTheMomentIsOneAfterIt(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'closed', 'created_at' => self::MOMENT], ['event' => 'reopened', 'created_at' => self::MOMENT]];

        self::assertTrue($this->hasOneAfter($issue));
    }

    public function testAReopeningListedBeforeTheCloseInTheSecondOfTheMomentIsNotAfterIt(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'reopened', 'created_at' => self::MOMENT], ['event' => 'closed', 'created_at' => self::MOMENT]];

        self::assertFalse($this->hasOneAfter($issue));
    }

    public function testAReopeningAfterACloseFromBeforeTheMomentIsNotAfterIt(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'closed', 'created_at' => '2026-11-25T09:59:59Z'], ['event' => 'reopened', 'created_at' => '2026-11-25T10:00:01Z']];

        self::assertFalse($this->hasOneAfter($issue));
    }

    public function testAShortPageThatNamesANextPageDoesNotHideAReopening(): void
    {
        $issue = new ScriptedIssue();
        $issue->eventsPerPage = 1;
        $issue->events = [['event' => 'closed', 'created_at' => self::MOMENT], ['event' => 'reopened', 'created_at' => '2026-11-25T10:00:01Z']];

        self::assertTrue($this->hasOneAfter($issue));
        self::assertContains('GET https://api.github.com/repos/acme/widget/issues/7/events?per_page=100&page=2', $issue->requests);
    }

    public function testAReopeningInTheSecondOfTheMomentOrBeforeItIsNotAfterIt(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'reopened', 'created_at' => '2026-11-25T09:59:59Z'], ['event' => 'reopened', 'created_at' => self::MOMENT]];

        self::assertFalse($this->hasOneAfter($issue));
    }

    public function testAnotherEventLaterThanTheMomentIsNoReopening(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'closed', 'created_at' => '2026-11-25T11:00:00Z'], ['event' => 'labeled', 'created_at' => '2026-11-25T11:00:00Z']];

        self::assertFalse($this->hasOneAfter($issue));
    }

    public function testAnIssueWithoutEventsWasNotReopened(): void
    {
        self::assertFalse($this->hasOneAfter(new ScriptedIssue()));
    }

    public function testAReopeningOnALaterPageIsFound(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = [['event' => 'closed', 'created_at' => self::MOMENT], ...array_fill(0, 100, ['event' => 'labeled', 'created_at' => self::MOMENT]), ['event' => 'reopened', 'created_at' => '2026-11-25T12:00:00Z']];

        self::assertTrue($this->hasOneAfter($issue));
        self::assertContains('GET https://api.github.com/repos/acme/widget/issues/7/events?per_page=100&page=2', $issue->requests);
    }

    public function testAnIssueWithMoreEventsThanThirtyFullPagesFailsTheRead(): void
    {
        $issue = new ScriptedIssue();
        $issue->events = array_fill(0, 3001, ['event' => 'labeled', 'created_at' => self::MOMENT]);

        $this->expectExceptionObject(new ForgeReadFailed('The issue holds more events than this forge reads.'));

        $this->hasOneAfter($issue);
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function eventsThatCannotBeRead(): iterable
    {
        yield 'an event that is no object' => [['reopened'], 'GitHub listed an event without its kind or time.'];
        yield 'an event without a time' => [[['event' => 'reopened']], 'GitHub listed an event without its kind or time.'];
        yield 'an event without a kind' => [[['created_at' => self::MOMENT]], 'GitHub listed an event without its kind or time.'];
        yield 'a close at no moment' => [[['event' => 'closed', 'created_at' => 'yesterday']], 'GitHub answered a moment this forge cannot read.'];
    }

    /**
     * @param list<mixed> $events
     */
    #[DataProvider('eventsThatCannotBeRead')]
    public function testEventsThatCannotBeReadFailTheRead(array $events, string $reason): void
    {
        $issue = new ScriptedIssue();
        $issue->events = $events;

        $this->expectExceptionObject(new ForgeReadFailed($reason));

        $this->hasOneAfter($issue);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function answersThatAreNoListing(): iterable
    {
        yield 'not JSON' => ['<html>', 'GitHub listed the events of an issue as something other than JSON.'];
        yield 'an object' => ['{}', 'GitHub answered an event listing that is not a list.'];
        yield 'a text' => ['"none"', 'GitHub answered an event listing that is not a list.'];
    }

    #[DataProvider('answersThatAreNoListing')]
    public function testAnAnswerThatIsNoListingFailsTheRead(string $answer, string $reason): void
    {
        $issue = new ScriptedIssue();
        $issue->eventsAnswer = $answer;

        try {
            $this->hasOneAfter($issue);
            self::fail('An answer that is no listing was read as one.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame($reason, $failed->getMessage());
        }
    }

    public function testAListingGitHubRefusesFailsTheRead(): void
    {
        $issue = new ScriptedIssue();
        $issue->refusal = 500;

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered 500 to a read of /repos/acme/widget/issues/7/events.'));

        $this->hasOneAfter($issue);
    }

    public function testAMomentThatIsNoneFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a moment this forge cannot read.'));

        new ScriptedIssue()->reopenings()->hasOneAfter(self::PATH, ScriptedIssue::NUMBER, 'yesterday');
    }

    private function hasOneAfter(ScriptedIssue $issue): bool
    {
        return $issue->reopenings()->hasOneAfter(self::PATH, ScriptedIssue::NUMBER, self::MOMENT);
    }
}
