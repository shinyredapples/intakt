<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\RedactedSpans;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The secret values of the login a job signs in with, kept to redact them from what the job leaves in records; in a SensitiveParameterValue, because a trace that holds the job's spec shows this object.
#[Exclude]
final readonly class HeldLogin
{
    private SensitiveParameterValue $values;

    public function __construct(#[SensitiveParameter] string ...$values)
    {
        // Trimmed, because a login file may end in a newline the login itself does not have.
        $spelled = array_map(static fn (string $value): string => strtolower(trim($value)), array_values($values));

        $this->values = new SensitiveParameterValue(array_filter($spelled, static fn (string $value): bool => '' !== $value));
    }

    // In any letter case and percent-encoded too, because the proxy logs a host in lower case and a client encodes what an address cannot hold.
    public function redactedIn(string $address): string
    {
        $lowered = strtolower($address);
        $spans = new RedactedSpans();

        foreach ($this->values->getValue() as $value) {
            // From every place that can start the login on its own, because decoding the whole address takes the first letters of a login after a stray "%3" as part of an encoded byte.
            $starts = '%'.$value[0];
            for ($start = strcspn($lowered, $starts); $start < strlen($lowered); $start += 1 + strcspn($lowered, $starts, $start + 1)) {
                foreach ($this->endsOf($value, $lowered, $start) as $end) {
                    $spans->add($start, $end);
                }
            }
        }

        return $spans->replacedIn($address);
    }

    // More than one end is possible, because a "%25" in the address is a percent sign of the login as it is or as encoded.
    /**
     * @return array<int>
     */
    private function endsOf(#[SensitiveParameter] string $value, string $address, int $start): array
    {
        $places = [$start];
        for ($read = 0; [] !== $places && $read < strlen($value); ++$read) {
            $after = array_map(fn (int $place): array => $this->placesAfter($value[$read], $address, $place), $places);
            $places = array_unique(array_merge(...$after));
        }

        return $places;
    }

    /**
     * @return list<int>
     */
    private function placesAfter(#[SensitiveParameter] string $byte, string $address, int $place): array
    {
        $asItIs = substr($address, $place, 1) === $byte ? [$place + 1] : [];
        $spelled = substr($address, $place, 3);
        $isEncoded = 1 === preg_match('/^%[0-9a-f]{2}$/D', $spelled) && strtolower(rawurldecode($spelled)) === $byte;

        return $isEncoded ? [...$asItIs, $place + 3] : $asItIs;
    }
}
