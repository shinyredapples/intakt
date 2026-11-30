<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Infrastructure\StoredFindingIdsNormalizer;
use Intakt\Core\Review\Infrastructure\StoredFindingNormalizer;
use Intakt\Core\Review\Infrastructure\StoredJsonEncoder;
use Intakt\Core\Review\Infrastructure\StoredLabelsNormalizer;
use Intakt\Core\Review\Infrastructure\StoredP1KeysNormalizer;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;

#[CoversClass(StoredLabelsNormalizer::class)]
#[UsesClass(Labels::class)]
#[UsesClass(ReviewStarted::class)]
#[UsesClass(StoredFindingIdsNormalizer::class)]
#[UsesClass(StoredFindingNormalizer::class)]
#[UsesClass(StoredJsonEncoder::class)]
#[UsesClass(StoredP1KeysNormalizer::class)]
final class StoredLabelsNormalizerTest extends TestCase
{
    public function testLabelsAreWrittenAsAListAndReadBack(): void
    {
        $normalizer = new StoredLabelsNormalizer();
        $labels = new Labels('review:full', 'status:in-review');

        self::assertTrue($normalizer->supportsNormalization($labels));
        self::assertFalse($normalizer->supportsNormalization(new stdClass()));
        self::assertSame(['review:full', 'status:in-review'], $normalizer->normalize($labels));
        self::assertTrue($normalizer->supportsDenormalization(['review:full'], Labels::class));
        self::assertFalse($normalizer->supportsDenormalization(['review:full'], stdClass::class));
        self::assertEquals($labels, $normalizer->denormalize(['review:full', 'status:in-review'], Labels::class));
        self::assertSame([Labels::class => true], $normalizer->getSupportedTypes(null));
    }

    public function testAnotherValueIsNotNormalized(): void
    {
        $this->expectException(LogicException::class);

        new StoredLabelsNormalizer()->normalize(new stdClass());
    }

    #[TestWith(['review:full'], 'a string')]
    #[TestWith([['review:full', 3]], 'a list with a number')]
    #[TestWith([['a' => 'review:full']], 'a map')]
    public function testAStoredValueThatIsNoListOfStringsIsRefused(mixed $stored): void
    {
        $this->expectException(UnexpectedValueException::class);

        new StoredLabelsNormalizer()->denormalize($stored, Labels::class);
    }

    #[TestWith(['"review:full"'], 'a string')]
    #[TestWith(['["review:full",3]'], 'a list with a number')]
    #[TestWith(['{"a":"review:full"}'], 'a map')]
    public function testAStoredStartWhoseLabelsAreNoListOfStringsIsRefused(string $labels): void
    {
        $row = '{"round":"r1","project":"alpha","reviewers":2,"change":"feat/x","number":1,"task":"T7","labels":'.$labels.'}';

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIsOrContains('must be a list of strings');

        StoredSerializerFactory::create()->deserialize($row, ReviewStarted::class, JsonEncoder::FORMAT);
    }
}
