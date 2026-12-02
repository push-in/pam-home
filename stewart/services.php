<?php

declare(strict_types=1);

use Automations\Support\Camera;
use Automations\Support\HomeAssistantCamera;
use Automations\Support\Notifier;
use Automations\Support\TelegramNotifier;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// Apps receive these by type in their constructor.
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire();

    $services->load('Automations\\Support\\', __DIR__ . '/apps/Support/');
    $services->alias(Notifier::class, TelegramNotifier::class);
    $services->alias(Camera::class, HomeAssistantCamera::class);
};
