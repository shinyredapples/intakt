<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\OwnerDecision;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnerOnlyWrites;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerOnlyWrites::class)]
#[UsesClass(OwnerDecision::class)]
final class OwnerOnlyWritesTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string REPOSITORY = '/repos/acme/widget';
    private const string DECISION = 'The text is an owner\'s decision on a head (approve or changes with its commit id), which only the owner\'s own account writes, so Intakt does not post it.';
    private const string REVIEW = 'Intakt posts a review on GitHub only as a comment, never as an approval or a request for changes, so it is not sent.';

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function reviewsThatDecide(): iterable
    {
        yield 'an approving review' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['event' => 'APPROVE', 'body' => 'Fine.']];
        yield 'a review requesting changes' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['event' => 'REQUEST_CHANGES', 'body' => 'Not yet.']];
        yield 'a review without an event, which stays pending' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['body' => 'Fine.']];
        yield 'a pending review submitted as an approval' => ['POST', self::REPOSITORY.'/pulls/7/reviews/9/events', ['event' => 'APPROVE']];
        yield 'a dismissal of the owner\'s review' => ['PUT', self::REPOSITORY.'/pulls/7/reviews/9/dismissals', ['message' => 'Old.']];
        yield 'an approving review at the full address' => ['POST', 'https://api.github.com'.self::REPOSITORY.'/pulls/7/reviews', ['event' => 'APPROVE']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('reviewsThatDecide')]
    public function testAReviewOfAnyKindButACommentIsRefused(string $method, string $url, array $payload): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed(self::REVIEW));

        OwnerOnlyWrites::refuseRequest($method, $url, ['json' => $payload]);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function writtenDecisions(): iterable
    {
        yield 'a comment review that approves in words' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['event' => 'COMMENT', 'body' => 'approve '.self::HEAD]];
        yield 'a comment review that sends the head back' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['event' => 'COMMENT', 'body' => 'changes '.self::HEAD]];
        yield 'an approving comment' => ['POST', self::REPOSITORY.'/issues/7/comments', ['body' => 'approve '.self::HEAD]];
        yield 'a comment that sends the head back' => ['POST', self::REPOSITORY.'/issues/7/comments', ['body' => 'changes '.self::HEAD]];
        yield 'a comment edited into an approval' => ['PATCH', self::REPOSITORY.'/issues/comments/99', ['body' => 'approve '.self::HEAD]];
        yield 'an approving comment on a line' => ['POST', self::REPOSITORY.'/pulls/7/comments', ['body' => 'approve '.self::HEAD]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('writtenDecisions')]
    public function testAWriteOfAnOwnersDecisionIsRefused(string $method, string $url, array $payload): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed(self::DECISION));

        OwnerOnlyWrites::refuseRequest($method, $url, ['json' => $payload]);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function allowedRequests(): iterable
    {
        yield 'a comment review' => ['POST', self::REPOSITORY.'/pulls/7/reviews', ['json' => ['event' => 'COMMENT', 'body' => 'Two reviewers approve.']]];
        yield 'a comment' => ['POST', self::REPOSITORY.'/issues/7/comments', ['json' => ['body' => 'To approve, comment `approve '.self::HEAD.'`.']]];
        yield 'a read of the reviews' => ['GET', self::REPOSITORY.'/pulls/7/reviews', []];
        yield 'a read of the comments' => ['GET', self::REPOSITORY.'/issues/7/comments', []];
        yield 'an issue, whose text approves nothing' => ['POST', self::REPOSITORY.'/issues', ['json' => ['title' => 'Task', 'body' => 'changes '.self::HEAD]]];
        yield 'a label on an issue of a repository named reviews' => ['POST', '/repos/pulls/reviews/issues/7/labels', ['json' => ['labels' => ['blocker']]]];
        yield 'a commit status' => ['POST', self::REPOSITORY.'/statuses/'.self::HEAD, ['json' => ['state' => 'success']]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('allowedRequests')]
    #[DoesNotPerformAssertions]
    public function testEveryOtherRequestPassesThrough(string $method, string $url, array $options): void
    {
        OwnerOnlyWrites::refuseRequest($method, $url, $options);
    }
}
