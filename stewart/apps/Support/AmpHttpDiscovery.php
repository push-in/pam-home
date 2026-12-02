<?php

declare(strict_types=1);

namespace Automations\Support;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Psr7\PsrHttpClient;
use Http\Discovery\ClassDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;

/**
 * Makes PSR-18 discovery (used by the Anthropic SDK) find amphp's client, so Claude calls suspend the fiber instead
 * of blocking the Stewart worker.
 */
final class AmpHttpDiscovery implements DiscoveryStrategy
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (!self::$registered) {
            ClassDiscovery::prependStrategy(self::class);
            self::$registered = true;
        }
    }

    public static function client(): PsrHttpClient
    {
        $factory = new Psr17Factory();

        return new PsrHttpClient(HttpClientBuilder::buildDefault(), new PsrAdapter($factory, $factory));
    }

    /** @return list<array{class: callable, condition: string}> */
    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class
            ? [['class' => self::client(...), 'condition' => PsrHttpClient::class]]
            : [];
    }
}
