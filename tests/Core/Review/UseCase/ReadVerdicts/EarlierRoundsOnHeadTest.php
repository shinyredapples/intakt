<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Review\Contract\EarlierReviewTokens;
use Intakt\Core\Review\Contract\EarlierRoundsOnHead;
use Intakt\Core\Review\UseCase\ReadVerdicts\EarlierRoundsOnHeadHandler;
use Intakt\Core\Review\UseCase\ReadVerdicts\RoundNotFound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(EarlierRoundsOnHeadHandler::class)]
#[CoversClass(EarlierRoundsOnHead::class)]
#[CoversClass(EarlierReviewTokens::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewToken::class)]
#[UsesClass(RoundNotFound::class)]
final class EarlierRoundsOnHeadTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private RoundFixture $fixture;

    public function testOnlyTheEarlierRoundsOfTheSameHeadAreNamedNewestFirst(): void
    {
        $first = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD);
        $this->fixture->startAtHead('https://github.com/acme/widgets/pull/8', SampleIdentity::HEAD);
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $third = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        self::assertSame([$second, $first], $this->earlierThan($third));
    }

    public function testTheFirstRoundOfAHeadHasNoEarlierOne(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD);
        $first = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        self::assertSame([], $this->earlierThan($first));
    }

    public function testAnUnknownRoundHasNoAnswer(): void
    {
        $this->expectException(RoundNotFound::class);

        $this->earlierThan('0199f0a0-0000-7000-8000-000000000000');
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    /**
     * @return list<string>
     */
    private function earlierThan(string $roundId): array
    {
        $earlier = new EarlierRoundsOnHeadHandler($this->fixture->transactions())(new EarlierRoundsOnHead($roundId));

        return array_map(static fn (ReviewToken $token): string => $token->value, $earlier->tokens);
    }
}
