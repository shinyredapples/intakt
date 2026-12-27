<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubCommentEdits::class)]
#[UsesClass(IssueComment::class)]
final class GitHubCommentEditsTest extends TestCase
{
    private const string UNEDITED = '{"id":"IC_1","lastEditedAt":null,"includesCreatedEdit":false}';

    /** @var list<list<string>> */
    private array $asked = [];

    public function testOnlyACommentWithNoRecordedEditIsNeverEditedAndKeepsItsKey(): void
    {
        $comments = [3 => $this->comment('IC_1'), 5 => $this->comment('IC_2'), 8 => $this->comment('IC_3')];
        $nodes = '{"id":"IC_3","lastEditedAt":null,"includesCreatedEdit":true},{"id":"IC_2","lastEditedAt":"2026-11-25T09:00:00Z","includesCreatedEdit":false},'.self::UNEDITED;

        self::assertSame([3 => $comments[3]], $this->edits($this->nodes($nodes))->neverEditedOf($comments));
        self::assertSame([['IC_1', 'IC_2', 'IC_3']], $this->asked);
    }

    public function testNoCommentAsksGitHubNothing(): void
    {
        self::assertSame([[], []], [$this->edits('')->neverEditedOf([]), $this->asked]);
    }

    public function testMoreCommentsThanOneQueryTakesAreAskedInTurn(): void
    {
        $comments = array_map(fn (int $number): IssueComment => $this->comment('IC_'.$number), range(1, 101));

        self::assertCount(101, $this->edits(null)->neverEditedOf($comments));
        self::assertSame([100, 1], array_map(count(...), $this->asked));
    }

    #[TestWith(['not json'], 'no JSON')]
    #[TestWith(['7'], 'no object')]
    #[TestWith(['{"data":null}'], 'no data')]
    #[TestWith(['{"data":{"nodes":[null]}}'], 'a comment deleted since the listing')]
    #[TestWith(['{"data":{"nodes":[]}}'], 'no answer for the comment')]
    #[TestWith(['{"data":{"nodes":[{"id":"IC_2","lastEditedAt":null,"includesCreatedEdit":false}]}}'], 'an answer for another comment')]
    #[TestWith(['{"data":{"nodes":[{"lastEditedAt":null,"includesCreatedEdit":false}]}}'], 'no id')]
    #[TestWith(['{"data":{"nodes":[{"id":"IC_1","includesCreatedEdit":false}]}}'], 'no edit time field')]
    #[TestWith(['{"data":{"nodes":[{"id":"IC_1","lastEditedAt":7,"includesCreatedEdit":false}]}}'], 'an edit time that is no text')]
    #[TestWith(['{"data":{"nodes":[{"id":"IC_1","lastEditedAt":null}]}}'], 'no edit mark')]
    #[TestWith(['{"data":{"nodes":['.self::UNEDITED.']},"errors":[{"message":"partial"}]}'], 'errors beside the answer')]
    public function testAnAnswerThatDoesNotProveTheCommentUneditedFailsTheRead(string $answer): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->edits($answer)->neverEditedOf([$this->comment('IC_1')]);
    }

    public function testACommentGitHubListedWithoutItsIdFailsTheReadUnasked(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a comment without the id its edits are read by.'));

        $this->edits($this->nodes(self::UNEDITED))->neverEditedOf([$this->comment(null)]);
    }

    public function testARefusedReadSaysTheCredentialsWereRefused(): void
    {
        try {
            $this->edits(new MockResponse('{}', ['http_code' => 401]))->neverEditedOf([$this->comment('IC_1')]);
            self::fail('A refused read must fail.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('GitHub answered 401 to a read of the comment edits.', $failed->getMessage());
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    public function testAnUnreachableGitHubFailsTheReadWithoutTheRequest(): void
    {
        try {
            $this->edits(new MockResponse([new TransportException('offline')]))->neverEditedOf([$this->comment('IC_1')]);
            self::fail('An unreachable forge must fail.');
        } catch (ForgeReadFailed $failed) {
            self::assertStringStartsWith('GitHub could not be reached', $failed->getMessage());
            self::assertNull($failed->getPrevious());
        }
    }

    private function comment(?string $nodeId): IssueComment
    {
        return new IssueComment('owner', true, null, false, 'changes', '2026-11-25T09:00:00Z', $nodeId);
    }

    private function nodes(string $nodes): string
    {
        return '{"data":{"nodes":['.$nodes.']}}';
    }

    // Null answers every comment asked for as never edited, because a test of many comments cannot write their answers out.
    private function edits(MockResponse|string|null $answer): GitHubCommentEdits
    {
        $identity = new RecordedTrust(TrustChecks::clock());
        $wiring = TrustChecks::wiring(new MockHttpClient(function (string $method, string $url, array $options) use ($answer, $identity): ResponseInterface {
            if ('/graphql' !== parse_url($url, PHP_URL_PATH)) {
                return $identity->answer($url, $options);
            }

            $ids = $this->idsIn(is_string($options['body'] ?? null) ? $options['body'] : '');
            $this->asked[] = $ids;

            return $answer instanceof MockResponse ? $answer : new MockResponse($answer ?? $this->nodes(implode(',', array_map(static fn (string $id): string => str_replace('IC_1', $id, self::UNEDITED), $ids))));
        }, 'https://api.github.com'));

        return new GitHubCommentEdits($wiring->calls, $wiring->tokens);
    }

    /**
     * @return list<string>
     */
    private function idsIn(string $body): array
    {
        $request = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $variables = is_array($request) ? ($request['variables'] ?? null) : null;
        $ids = is_array($variables) ? ($variables['ids'] ?? null) : null;

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }
}
