<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Review\Contract\ReviewTokensOnHead;
use Intakt\Core\Review\Contract\RoundsOnHead;
use Intakt\Core\Review\UseCase\ReadVerdicts\RoundsOnHeadHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(RoundsOnHeadHandler::class)]
#[CoversClass(RoundsOnHead::class)]
#[CoversClass(ReviewTokensOnHead::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewToken::class)]
final class RoundsOnHeadTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private RoundFixture $fixture;

    public function testOnlyTheRoundsOfTheSameHeadAreNamedNewestFirst(): void
    {
        $first = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD);
        $this->fixture->startAtHead('https://github.com/acme/widgets/pull/8', SampleIdentity::HEAD);
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $third = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        self::assertSame([$third, $second, $first], $this->valuesOf($this->onTheHead()->tokens));
    }

    public function testOnlyTheRoundsBeforeTheNamedOneAreEarlier(): void
    {
        $first = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $second = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $third = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        self::assertSame([$second, $first], $this->valuesOf($this->onTheHead()->earlierThan($third)));
        self::assertSame([], $this->onTheHead()->earlierThan($first));
    }

    public function testARoundOfAnotherHeadHasNoEarlierOneOnThisHead(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $elsewhere = $this->fixture->startAtHead(self::PULL, SampleIdentity::NEW_HEAD);

        self::assertSame([], $this->onTheHead()->earlierThan($elsewhere));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function onTheHead(): ReviewTokensOnHead
    {
        return new RoundsOnHeadHandler($this->fixture->transactions())(new RoundsOnHead('alpha', self::PULL, new CommitId(SampleIdentity::HEAD)));
    }

    /**
     * @param list<ReviewToken> $tokens
     *
     * @return list<string>
     */
    private function valuesOf(array $tokens): array
    {
        return array_map(static fn (ReviewToken $token): string => $token->value, $tokens);
    }
}
