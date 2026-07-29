<?php

declare(strict_types=1);

namespace PixBb\Service;

interface WebhookRegistrationProviderInterface
{
    public function registerWebhook(string $webhookUrl): void;
}
