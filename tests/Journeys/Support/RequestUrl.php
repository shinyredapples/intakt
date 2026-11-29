<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\HttpClient\HttpClientTrait;

// The absolute URL a request goes to, resolved against its base_uri by Symfony's own rules (as HttpClientDataCollector reuses them), so a relative URL is routed by the address the client will really call.
final class RequestUrl
{
    use HttpClientTrait;

    public static function of(string $url, ?string $baseUri): string
    {
        // Unchanged without a base, because a client then sends the URL as given or refuses it itself.
        if (null === $baseUri || '' === $baseUri) {
            return $url;
        }

        return implode('', array_filter(self::resolveUrl(self::parseUrl($url), self::parseUrl($baseUri)), is_string(...)));
    }
}
