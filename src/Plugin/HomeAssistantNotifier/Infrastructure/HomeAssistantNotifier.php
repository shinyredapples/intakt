<?php

declare(strict_types=1);

namespace Intakt\Plugin\HomeAssistantNotifier\Infrastructure;

use Intakt\Plugin\HomeAssistantNotifier\Contract\HomeAssistantSettings;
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
    // A fixed reason, because the client's own message can quote the address with its user information or the token, and the reason is recorded in the ledger and printed.
    public const string NOT_REACHED = 'Home Assistant was not reached (connection refused, timeout, TLS failure or an address the client refused).';
    private const float TIMEOUT_SECONDS = 10.0;
    // A whole-request deadline next to the idle timeout, because a trickling answer resets the idle timeout and would hold the caller's lock for as long as it trickles.
    private const float DEADLINE_SECONDS = 20.0;

    public function __construct(
        private HttpClientInterface $client,
        #[Autowire(env: 'default::'.HomeAssistantSettings::URL)]
        private ?string $url,
        #[Autowire(env: 'default::'.HomeAssistantSettings::TOKEN)]
        #[SensitiveParameter]
        private ?string $token,
        #[Autowire(env: 'default::'.HomeAssistantSettings::NOTIFY_SERVICE)]
        private ?string $service,
    ) {
    }

    public function deliver(Notice $notice): Delivery
    {
        $endpoint = $this->missingSetting() ?? $this->endpoint();

        if (is_string($endpoint)) {
            return Delivery::failed(self::NAME, $endpoint);
        }

        // No redirects, because a redirect to a login page that answers 200 would count as a delivery nobody received.
        try {
            $status = $this->client->request('POST', $endpoint->toString(), [
                'auth_bearer' => (string) $this->token,
                'json' => ['title' => 'Intakt: '.$notice->project, 'message' => $notice->message],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::DEADLINE_SECONDS,
                'max_redirects' => 0,
            ])->getStatusCode();
        } catch (TransportExceptionInterface) {
            return Delivery::failed(self::NAME, self::NOT_REACHED);
        }

        return $status >= 200 && $status < 300 ? Delivery::delivered(self::NAME) : Delivery::failed(self::NAME, sprintf('Home Assistant answered HTTP %d.', $status));
    }

    private function missingSetting(): ?string
    {
        $settings = [HomeAssistantSettings::URL => $this->url, HomeAssistantSettings::TOKEN => $this->token, HomeAssistantSettings::NOTIFY_SERVICE => $this->service];
        $missing = array_key_first(array_filter($settings, static fn (?string $value): bool => null === $value || '' === $value));

        return null === $missing ? null : sprintf('Home Assistant is not configured: %s is empty.', $missing);
    }

    // The reason as text when a setting is malformed; the service name becomes a path segment, so only Home Assistant's own service-name characters are let through.
    private function endpoint(): Uri|string
    {
        $base = Uri::parse((string) $this->url);

        if (!$base instanceof Uri || !in_array($base->getScheme(), ['http', 'https'], true) || null === $base->getHost() || null !== $base->getQuery() || null !== $base->getFragment()) {
            return HomeAssistantSettings::URL.' is not an http or https address.';
        }

        // Refused and named without its value, because a password in the address would otherwise reach the ledger through a reason.
        if (null !== $base->getRawUserInfo()) {
            return HomeAssistantSettings::URL.' has a user name or password in it; give the token in '.HomeAssistantSettings::TOKEN.' instead.';
        }

        if (1 !== preg_match('/^[a-z0-9_]+$/D', (string) $this->service)) {
            return HomeAssistantSettings::NOTIFY_SERVICE.' is not a service name (lowercase letters, digits and underscores).';
        }

        // Checked here and named without its value, because the HTTP client's own refusal quotes the token, and the reason is recorded in the ledger and printed.
        if (1 === preg_match('/[^\x21-\x7E]/', (string) $this->token)) {
            return HomeAssistantSettings::TOKEN.' is not a bearer token (it has spaces or characters outside printable ASCII).';
        }

        return $base->withPath(rtrim($base->getPath(), '/').'/api/services/notify/'.$this->service);
    }
}
