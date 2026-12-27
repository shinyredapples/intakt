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
        // Each byte with its place in the address, because an encoded byte takes three characters there and one once decoded.
        preg_match_all('/%[0-9a-f]{2}|./is', $address, $bytes, PREG_OFFSET_CAPTURE);
        $places = [...array_column($bytes[0], 1), strlen($address)];
        $spans = new RedactedSpans();

        // As logged too, because decoding takes the first letters of a login after a stray "%3" as part of an encoded byte.
        foreach ($this->values->getValue() as $value) {
            foreach ($this->startsOf($value, strtolower($address)) as $at) {
                $spans->add($at, $at + strlen($value));
            }
            foreach ($this->startsOf($value, strtolower(rawurldecode($address))) as $at) {
                $spans->add($places[$at], $places[$at + strlen($value)]);
            }
        }

        return $spans->replacedIn($address);
    }

    /**
     * @return list<int>
     */
    private function startsOf(#[SensitiveParameter] string $value, string $address): array
    {
        $starts = [];
        $at = -1;
        while (false !== $at = strpos($address, $value, $at + 1)) {
            $starts[] = $at;
        }

        return $starts;
    }
}
