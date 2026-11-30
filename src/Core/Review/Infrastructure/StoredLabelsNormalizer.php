<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Labels;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

// Only on the stored serializer, because review_started rows keep the labels as a JSON list of strings, as they were written before the labels were one value.
#[AutoconfigureTag('serializer.normalizer', ['serializer' => 'stored'])]
final readonly class StoredLabelsNormalizer implements NormalizerInterface, DenormalizerInterface
{
    /**
     * @param array<string, mixed> $context
     *
     * @return list<string>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof Labels) {
            throw new LogicException(sprintf('Only a "%s" is normalized here.', Labels::class));
        }

        return iterator_to_array($data, false);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Labels;
    }

    // A stored row is read back as data, so a value that does not decode to a list of strings fails instead of reading as no labels. A JSON object is an array before this check, so it is judged as that array.
    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw $this->notLabels();
        }

        $labels = [];
        foreach ($data as $label) {
            $labels[] = is_string($label) ? $label : throw $this->notLabels();
        }

        return new Labels(...$labels);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return Labels::class === $type;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Labels::class => true];
    }

    private function notLabels(): UnexpectedValueException
    {
        return new UnexpectedValueException(sprintf('A stored "%s" must be a list of strings.', Labels::class));
    }
}
