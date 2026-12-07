<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\HomeAssistantNotifier;

use Intakt\Plugin\HomeAssistantNotifier\Infrastructure\HomeAssistantNotifier;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(HomeAssistantNotifier::class)]
#[UsesClass(Delivery::class)]
#[UsesClass(Notice::class)]
final class HomeAssistantNotifierTest extends TestCase
{
    private const string URL = 'http://localhost:8123';
    private const string TOKEN = 'test-token';
    private const string SERVICE = 'mobile_app_phone';

    public function testHomeAssistantReceivesTheNoticeOnItsNotifyServiceWithTheBearerToken(): void
    {
        $response = new MockResponse('[]');
        $client = new MockHttpClient($response);

        $delivery = new HomeAssistantNotifier($client, self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertTrue($delivery->confirmed());
        self::assertSame('home_assistant', $delivery->notifier);
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('http://localhost:8123/api/services/notify/mobile_app_phone', $response->getRequestUrl());
        $headers = $response->getRequestOptions()['headers'];
        self::assertIsArray($headers);
        self::assertContains('Authorization: Bearer test-token', $headers);
        self::assertSame('{"title":"Intakt: alpha","message":"Task #7 of alpha needs you."}', $response->getRequestOptions()['body']);
    }

    public function testABaseUrlWithAPathKeepsItBeforeTheNotifyService(): void
    {
        $response = new MockResponse('[]');

        new HomeAssistantNotifier(new MockHttpClient($response), 'https://localhost/home/', self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertSame('https://localhost/home/api/services/notify/mobile_app_phone', $response->getRequestUrl());
    }

    public function testARefusingHomeAssistantGivesAFailedDelivery(): void
    {
        $client = new MockHttpClient(new MockResponse('{"message":"401: Unauthorized"}', ['http_code' => 401]));

        $delivery = new HomeAssistantNotifier($client, self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertFalse($delivery->confirmed());
        self::assertSame('Home Assistant answered HTTP 401.', $delivery->failure);
    }

    public function testAnUnreachableHomeAssistantGivesAFailedDelivery(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));

        $delivery = new HomeAssistantNotifier($client, self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertFalse($delivery->confirmed());
        self::assertSame(HomeAssistantNotifier::NOT_REACHED, $delivery->failure);
    }

    public function testATokenTheHttpClientWouldQuoteGivesAFailedDeliveryThatDoesNotNameIt(): void
    {
        $client = new MockHttpClient(static fn (): never => self::fail('No request was expected.'));

        $delivery = new HomeAssistantNotifier($client, self::URL, 'dummy-token trailing', self::SERVICE)->deliver($this->notice());

        self::assertSame('HOME_ASSISTANT_TOKEN is not a bearer token (it has spaces or characters outside printable ASCII).', $delivery->failure);
    }

    public function testATransportMessageThatQuotesTheAddressOrTheTokenIsNotPassedOn(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Refused for '.self::URL.' with '.self::TOKEN]));

        $delivery = new HomeAssistantNotifier($client, self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertSame(HomeAssistantNotifier::NOT_REACHED, $delivery->failure);
        self::assertStringNotContainsString(self::TOKEN, (string) $delivery->failure);
        self::assertStringNotContainsString(self::URL, (string) $delivery->failure);
    }

    public function testAnAddressWithAPasswordAndAPortOutOfRangeGivesAFailedDeliveryThatDoesNotNameIt(): void
    {
        $client = new MockHttpClient(static fn (): never => self::fail('No request was expected.'));

        $delivery = new HomeAssistantNotifier($client, 'http://user:dummy-password@localhost:65536', self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertFalse($delivery->confirmed());
        self::assertStringNotContainsString('dummy-password', (string) $delivery->failure);
        self::assertStringNotContainsString('localhost', (string) $delivery->failure);
    }

    public function testAPortOutOfRangeTheClientRefusesGivesAFailedDeliveryThatDoesNotQuoteTheAddress(): void
    {
        $delivery = new HomeAssistantNotifier(new MockHttpClient(), 'http://localhost:65536', self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertFalse($delivery->confirmed());
        self::assertStringNotContainsString('65536', (string) $delivery->failure);
    }

    public function testARedirectIsNotFollowedAndGivesAFailedDelivery(): void
    {
        $response = new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://localhost:8123/auth/login']]);

        $delivery = new HomeAssistantNotifier(new MockHttpClient($response), self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertSame('Home Assistant answered HTTP 302.', $delivery->failure);
        self::assertSame(0, $response->getRequestOptions()['max_redirects']);
    }

    public function testTheRequestHasAnOverallDeadlineNextToItsIdleTimeout(): void
    {
        $response = new MockResponse('[]');

        new HomeAssistantNotifier(new MockHttpClient($response), self::URL, self::TOKEN, self::SERVICE)->deliver($this->notice());

        self::assertSame(20.0, $response->getRequestOptions()['max_duration']);
        self::assertSame(10.0, $response->getRequestOptions()['timeout']);
    }

    /**
     * @param array{?string, ?string, ?string} $settings
     */
    #[DataProvider('incompleteSettings')]
    public function testIncompleteSettingsGiveAFailedDeliveryWithoutARequest(array $settings, string $reason): void
    {
        $client = new MockHttpClient(static fn (): never => self::fail('No request was expected.'));

        $delivery = new HomeAssistantNotifier($client, ...$settings)->deliver($this->notice());

        self::assertSame($reason, $delivery->failure);
    }

    /**
     * @return iterable<string, array{array{?string, ?string, ?string}, string}>
     */
    public static function incompleteSettings(): iterable
    {
        yield 'no url' => [[null, self::TOKEN, self::SERVICE], 'Home Assistant is not configured: HOME_ASSISTANT_URL is empty.'];
        yield 'empty url' => [['', self::TOKEN, self::SERVICE], 'Home Assistant is not configured: HOME_ASSISTANT_URL is empty.'];
        yield 'not a url' => [['localhost:8123', self::TOKEN, self::SERVICE], 'HOME_ASSISTANT_URL is not an http or https address.'];
        yield 'another scheme' => [['ftp://localhost', self::TOKEN, self::SERVICE], 'HOME_ASSISTANT_URL is not an http or https address.'];
        yield 'a query' => [['http://localhost:8123/?a=b', self::TOKEN, self::SERVICE], 'HOME_ASSISTANT_URL is not an http or https address.'];
        yield 'a user name' => [['http://user@localhost:8123', self::TOKEN, self::SERVICE], 'HOME_ASSISTANT_URL has a user name or password in it; give the token in HOME_ASSISTANT_TOKEN instead.'];
        yield 'a password' => [['http://user:dummy-password@localhost:8123', self::TOKEN, self::SERVICE], 'HOME_ASSISTANT_URL has a user name or password in it; give the token in HOME_ASSISTANT_TOKEN instead.'];
        yield 'no token' => [[self::URL, '', self::SERVICE], 'Home Assistant is not configured: HOME_ASSISTANT_TOKEN is empty.'];
        yield 'no service' => [[self::URL, self::TOKEN, null], 'Home Assistant is not configured: HOME_ASSISTANT_NOTIFY_SERVICE is empty.'];
        yield 'a service with a path' => [[self::URL, self::TOKEN, '../config'], 'HOME_ASSISTANT_NOTIFY_SERVICE is not a service name (lowercase letters, digits and underscores).'];
        yield 'a service with a domain' => [[self::URL, self::TOKEN, 'notify.phone'], 'HOME_ASSISTANT_NOTIFY_SERVICE is not a service name (lowercase letters, digits and underscores).'];
    }

    private function notice(): Notice
    {
        return new Notice(NoticeKind::Owner, 'alpha', '#7', 'state-1', 'Task #7 of alpha needs you.');
    }
}
