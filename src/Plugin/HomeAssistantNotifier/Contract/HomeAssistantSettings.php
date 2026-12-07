<?php

declare(strict_types=1);

namespace Intakt\Plugin\HomeAssistantNotifier\Contract;

// In the contract, because the notifier, its failure reasons and the settings page must name the same variables, and a typo in one of them would silently leave notices unsent.
final readonly class HomeAssistantSettings
{
    public const string URL = 'HOME_ASSISTANT_URL';
    public const string TOKEN = 'HOME_ASSISTANT_TOKEN';
    public const string NOTIFY_SERVICE = 'HOME_ASSISTANT_NOTIFY_SERVICE';
}
