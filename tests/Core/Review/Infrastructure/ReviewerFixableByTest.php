<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Infrastructure\AnswerForm;
use Intakt\Core\Review\Infrastructure\VerdictInText;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Serializer\SerializerInterface;

// With the application's own serializer, because the stored one reads the old name as the new one and a reviewer's answer must not be read that way.
#[CoversClass(VerdictInText::class)]
final class ReviewerFixableByTest extends KernelTestCase
{
    private const string ANSWER = '{"verdict":"changes","findings":[{"id":"F1","severity":"P2","file":"src/A.php","line":7,"symbol":null,"text":"Broken.","fixable_by":"%s","repeat":false,"requirement":null,"evidence":null,"regression":false,"gate_gap":false,"title":"A broken review result","kind":"logic"}],"resolved":[],"follow_ups":[]}';

    public function testAReviewerAnswerNamingTheDeveloperIsRead(): void
    {
        self::assertSame(FixableBy::Developer, $this->verdictOf('developer')->findings[0]->fixable_by);
    }

    public function testAReviewerAnswerNamingTheOwnerIsRead(): void
    {
        self::assertSame(FixableBy::Owner, $this->verdictOf('owner')->findings[0]->fixable_by);
    }

    public function testAReviewerAnswerNamingTheOldBuilderNameIsRefused(): void
    {
        $this->expectException(VerdictUnreadable::class);
        $this->expectExceptionMessageMatches('/must be one of the following values: "developer", "owner"/');

        $this->verdictOf('builder');
    }

    private function verdictOf(string $fixableBy): Verdict
    {
        $serializer = self::getContainer()->get(SerializerInterface::class);
        self::assertInstanceOf(SerializerInterface::class, $serializer);
        $reader = new VerdictInText($serializer, AnswerForm::Json);

        return new VerdictParser()->parseWith(static fn (): Verdict => $reader->verdictOf(sprintf(self::ANSWER, $fixableBy))->toVerdict());
    }
}
