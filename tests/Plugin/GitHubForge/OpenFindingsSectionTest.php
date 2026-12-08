<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsSection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFindingsSection::class)]
#[UsesClass(CommitId::class)]
final class OpenFindingsSectionTest extends TestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string MARKED = "<!-- intakt-open-findings -->\nOpen P2.\n<!-- /intakt-open-findings -->";

    public function testTheSectionIsAppendedAfterThePersonsText(): void
    {
        self::assertSame("Adds the thing.\n\n".self::MARKED, $this->bodyFor("Adds the thing.\n"));
    }

    public function testAnEmptyTextGetsOnlyTheSection(): void
    {
        self::assertSame(self::MARKED, $this->section()->bodyFor(['head' => ['sha' => self::HEAD], 'body' => null], new CommitId(self::HEAD)));
    }

    public function testAnEarlierSectionIsReplacedAndTheTextAroundItKept(): void
    {
        $body = "Before.\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->\nAfter.";

        self::assertSame("Before.\n".self::MARKED."\nAfter.", $this->bodyFor($body));
    }

    public function testATextThatAlreadyHoldsTheSectionNeedsNoWrite(): void
    {
        self::assertNull($this->bodyFor("Adds the thing.\n\n".self::MARKED));
    }

    public function testAStartMarkerWithoutItsEndGetsAWholeSectionAppended(): void
    {
        self::assertSame("Quotes <!-- intakt-open-findings --> here.\n\n".self::MARKED, $this->bodyFor('Quotes <!-- intakt-open-findings --> here.'));
    }

    public function testAPullRequestThatMovedPastTheJudgedHeadIsLeftAlone(): void
    {
        self::assertNull($this->section()->bodyFor(['head' => ['sha' => str_repeat('b', 40)], 'body' => 'Adds the thing.'], new CommitId(self::HEAD)));
    }

    public function testAPullRequestWithoutAHeadIsLeftAlone(): void
    {
        self::assertNull($this->section()->bodyFor(['body' => 'Adds the thing.'], new CommitId(self::HEAD)));
    }

    private function bodyFor(string $body): ?string
    {
        return $this->section()->bodyFor(['head' => ['sha' => self::HEAD], 'body' => $body], new CommitId(self::HEAD));
    }

    private function section(): OpenFindingsSection
    {
        return new OpenFindingsSection('Open P2.');
    }
}
