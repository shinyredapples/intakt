<?php

declare(strict_types=1);

namespace Intakt\Plugin\HomeAssistantNotifier\Contract;

// The environment variables that set up the Home Assistant notifier, named once for the notifier, its failure reasons and the settings page.
final readonly class HomeAssistantSettings
{
    public const string URL = 'HOME_ASSISTANT_URL';
    public const string TOKEN = 'HOME_ASSISTANT_TOKEN';
    public const string NOTIFY_SERVICE = 'HOME_ASSISTANT_NOTIFY_SERVICE';
}
