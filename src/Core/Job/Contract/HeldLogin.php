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
     * @return array<int, int>
     */
    private function endsOf(#[SensitiveParameter] string $value, string $address, int $start): array
    {
        $places = [$start];
        for ($read = 0; [] !== $places && $read < strlen($value); ++$read) {
            $after = [];
            foreach ($places as $place) {
                $logged = substr($address, $place, 1);
                if ($logged === $value[$read]) {
                    $after[$place + 1] = $place + 1;
                }
                if ('%' === $logged && $this->encodedByteAt($place, $address) === $value[$read]) {
                    $after[$place + 3] = $place + 3;
                }
            }
            $places = $after;
        }

        return $places;
    }

    private function encodedByteAt(int $place, string $address): ?string
    {
        $digits = substr($address, $place + 1, 2);

        return 2 === strlen($digits) && ctype_xdigit($digits) ? strtolower(rawurldecode('%'.$digits)) : null;
    }
}
