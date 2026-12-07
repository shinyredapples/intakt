## Symfony components

| HttpClient and Lock for owner notices | Home Assistant mobile push of an owner notice through `HttpClientInterface` with a per-request `timeout` and `auth_bearer`, a transport error or a status outside 2xx returned as a failed delivery, tested with `MockHttpClient`; one `LockFactory` lock per notice key, taken without waiting, around the check for a confirmed delivery, the push and its ledger row | in progress | T67 (#349, part #1573), `src/Plugin/HomeAssistantNotifier/Infrastructure/HomeAssistantNotifier.php`, `src/Plugin/Notifier/Infrastructure/LedgerNotices.php` |
