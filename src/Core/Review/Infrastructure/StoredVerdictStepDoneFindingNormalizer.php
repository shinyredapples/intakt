<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

// Only on the stored serializer, because a judge_done row written before the rename names the verdict note judge_note, and #1728 decision 2 keeps that row loading; the new key is the only one written.
#[AutoconfigureTag('serializer.normalizer', ['serializer' => 'stored'])]
final class StoredVerdictStepDoneFindingNormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    private const string VERDICT_NOTE = 'verdict_note';
    private const string OLD_VERDICT_NOTE = 'judge_note';
    private const string INNER = 'intakt_stored_verdict_step_done_finding_inner';

    /**
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        if (!is_array($data)) {
            throw new LogicException(sprintf('Only a "%s" decoded as an array is denormalized here.', VerdictStepDoneFinding::class));
        }

        return $this->denormalizer->denormalize($this->withCurrentNote($data), VerdictStepDoneFinding::class, $format, [...$context, self::INNER => true]);
    }

    // Arrays only, because the stored JSON is decoded into arrays and the object normalizer reads anything else as before.
    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return VerdictStepDoneFinding::class === $type && is_array($data) && !isset($context[self::INNER]);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [VerdictStepDoneFinding::class => false];
    }

    // The new key wins when a row holds both, so an old value never shadows the one a current writer stored.
    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function withCurrentNote(array $data): array
    {
        if (!array_key_exists(self::OLD_VERDICT_NOTE, $data)) {
            return $data;
        }

        $data[self::VERDICT_NOTE] = array_key_exists(self::VERDICT_NOTE, $data) ? $data[self::VERDICT_NOTE] : $data[self::OLD_VERDICT_NOTE];
        unset($data[self::OLD_VERDICT_NOTE]);

        return $data;
    }
}
