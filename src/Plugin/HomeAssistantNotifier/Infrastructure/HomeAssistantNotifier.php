<?php

declare(strict_types=1);

namespace Intakt\Plugin\HomeAssistantNotifier\Infrastructure;

use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\Notifier;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Uri\Rfc3986\Uri;

// Calls the notify service of the Home Assistant REST API (a mobile_app_<device> service pushes to the companion app); the settings are read on each push, so a missing one fails that delivery instead of the container.
#[AsAlias(Notifier::class)]
final readonly class HomeAssistantNotifier implements Notifier
{
    public const string NAME = 'home_assistant';
    private const float TIMEOUT_SECONDS = 10.0;

    public function __construct(
        private HttpClientInterface $client,
        #[Autowire(env: 'default::HOME_ASSISTANT_URL')]
        private ?string $url,
        #[Autowire(env: 'default::HOME_ASSISTANT_TOKEN')]
        #[SensitiveParameter]
        private ?string $token,
        #[Autowire(env: 'default::HOME_ASSISTANT_NOTIFY_SERVICE')]
        private ?string $service,
    ) {
    }

    public function deliver(Notice $notice): Delivery
    {
        $endpoint = $this->missingSetting() ?? $this->endpoint();

        if (is_string($endpoint)) {
            return Delivery::failed(self::NAME, $endpoint);
        }

        try {
            $status = $this->client->request('POST', $endpoint->toString(), [
                'auth_bearer' => (string) $this->token,
                'json' => ['title' => 'Intakt: '.$notice->project, 'message' => $notice->message],
                'timeout' => self::TIMEOUT_SECONDS,
            ])->getStatusCode();
        } catch (TransportExceptionInterface $failure) {
            return Delivery::failed(self::NAME, 'Home Assistant was not reached: '.$failure->getMessage());
        }

        return $status >= 200 && $status < 300 ? Delivery::delivered(self::NAME) : Delivery::failed(self::NAME, sprintf('Home Assistant answered HTTP %d.', $status));
    }

    private function missingSetting(): ?string
    {
        $settings = ['HOME_ASSISTANT_URL' => $this->url, 'HOME_ASSISTANT_TOKEN' => $this->token, 'HOME_ASSISTANT_NOTIFY_SERVICE' => $this->service];
        $missing = array_key_first(array_filter($settings, static fn (?string $value): bool => null === $value || '' === $value));

        return null === $missing ? null : sprintf('Home Assistant is not configured: %s is empty.', $missing);
    }

    // The reason as text when a setting is malformed; the service name becomes a path segment, so only Home Assistant's own service-name characters are let through.
    private function endpoint(): Uri|string
    {
        $base = Uri::parse((string) $this->url);

        if (!$base instanceof Uri || !in_array($base->getScheme(), ['http', 'https'], true) || null === $base->getHost() || null !== $base->getQuery() || null !== $base->getFragment()) {
            return 'HOME_ASSISTANT_URL is not an http or https address.';
        }

        if (1 !== preg_match('/^[a-z0-9_]+$/D', (string) $this->service)) {
            return 'HOME_ASSISTANT_NOTIFY_SERVICE is not a service name (lowercase letters, digits and underscores).';
        }

        return $base->withPath(rtrim($base->getPath(), '/').'/api/services/notify/'.$this->service);
    }
}
