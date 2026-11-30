<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\MilestoneItem;
use Intakt\Plugin\GitHubForge\Contract\OpenMilestone;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMilestones;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubMilestones::class)]
#[UsesClass(OpenMilestone::class)]
#[UsesClass(MilestoneItem::class)]
final class GitHubMilestonesTest extends TestCase
{
    /** @var list<array<mixed>> */
    private array $milestones = [];

    /** @var array<int, list<int>> */
    private array $items = [];

    /** @var list<string> */
    private array $requests = [];

    private ?string $answer = null;
    private int $status = 200;

    public function testEachOpenMilestoneComesWithItsNumberTitleDueDateAndOpenItems(): void
    {
        $this->milestones = [$this->milestone(4, '2026-11-01T07:00:00Z', 2), $this->milestone(5, '2026-11-01T07:00:00Z', 1), $this->milestone(6, null, 0)];
        $this->items = [4 => [11, 12], 5 => [13]];

        $milestones = $this->reads()->openOf('widget');

        $due = new DateTimeImmutable('2026-11-01T07:00:00', new DateTimeZone('UTC'));
        self::assertEquals([new OpenMilestone(4, 'Milestone 4', $due, [new MilestoneItem(11), new MilestoneItem(12)]), new OpenMilestone(5, 'Milestone 5', $due, [new MilestoneItem(13)]), new OpenMilestone(6, 'Milestone 6', null, [])], $milestones);
        self::assertContains('GET https://api.github.com/repos/acme/widget/issues?milestone=4&state=open&per_page=100&page=1', $this->requests);
    }

    public function testAMilestoneWithNoOpenItemCostsNoReadOfItsItems(): void
    {
        $this->milestones = [$this->milestone(6, '2026-10-01T07:00:00Z', 0)];

        $this->reads()->openOf('widget');

        self::assertSame(['GET https://api.github.com/repos/acme/widget/milestones?state=open&per_page=100&page=1'], $this->requests);
    }

    public function testEveryPageOfTheItemsIsRead(): void
    {
        $this->milestones = [$this->milestone(4, null, 101)];
        $this->items = [4 => range(1, 101)];

        self::assertCount(101, $this->reads()->openOf('widget')[0]->openItems);
    }

    public function testAMilestoneWithMoreItemsThanTenFullPagesFailsTheRead(): void
    {
        $this->milestones = [$this->milestone(4, null, 1000)];
        $this->items = [4 => range(1, 1000)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub lists more milestones or milestone items than this forge reads.'));

        $this->reads()->openOf('widget');
    }

    public function testAMilestoneCountedWithOpenItemsAndListedWithNoneFailsTheReadInsteadOfReadingAsEmpty(): void
    {
        $this->milestones = [$this->milestone(4, '2026-11-01T08:00:00Z', 1)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub counted 1 open items in milestone #4 and then listed none, so whether it is empty is not known until the next read.'));

        $this->reads()->openOf('widget');
    }

    public function testAMilestoneWithoutItsTitleFailsTheRead(): void
    {
        $this->milestones = [['number' => 4, 'due_on' => null, 'open_issues' => 0]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a milestone without its number, title, due date or count of open items.'));

        $this->reads()->openOf('widget');
    }

    public function testAnItemWithoutItsNumberFailsTheRead(): void
    {
        $this->milestones = [$this->milestone(4, null, 1)];
        $this->items = [4 => [0]];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a milestone item without its number.'));

        $this->reads()->openOf('widget');
    }

    public function testAnObjectInPlaceOfTheListFailsTheRead(): void
    {
        $this->answer = '{}';

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a milestone listing that is not a list.'));

        $this->reads()->openOf('widget');
    }

    public function testARefusedReadSaysTheCredentialsWereRefused(): void
    {
        $this->status = 401;

        try {
            $this->reads()->openOf('widget');
            self::fail('A refused read must fail.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('GitHub answered 401 to a read of the milestones.', $failed->getMessage());
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function milestone(int $number, ?string $due, int $open): array
    {
        return ['number' => $number, 'title' => 'Milestone '.$number, 'due_on' => $due, 'open_issues' => $open];
    }

    private function reads(): GitHubMilestones
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt(ScriptedIssue::APP_ID, AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answerTo(...), 'https://api.github.com'), $readings, $tokens);

        return new GitHubMilestones($calls, new CheckedInstallationTokens($readBack, $tokens), new WatchedRepositories(['widget' => ['github' => 'acme/widget']]), new GitHubMoments());
    }

    private function answerTo(string $method, string $url): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;
        if (200 !== $this->status || null !== $this->answer) {
            return new MockResponse($this->answer ?? '{"message":"Refused"}', ['http_code' => $this->status]);
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
        $listed = is_numeric($query['milestone'] ?? null)
            ? array_map(static fn (int $number): array => ['number' => $number], $this->items[(int) $query['milestone']] ?? [])
            : $this->milestones;

        return new MockResponse(json_encode(array_slice($listed, ($page - 1) * 100, 100), JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }
}
