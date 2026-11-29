<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\HttpClient\HttpClientTrait;

// The absolute URL a request goes to, resolved against its base_uri with Symfony's own HttpClientTrait (as HttpClientDataCollector reuses it), not Uri\Rfc3986\Uri::resolve(), because the real client resolves with exactly these methods and a second implementation could route a URL to another address than the one called; the trait's static property is why the class cannot be readonly.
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
