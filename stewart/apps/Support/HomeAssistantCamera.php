<?php

declare(strict_types=1);

namespace Automations\Support;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Psr\Log\LoggerInterface;

/** Stills of a Home Assistant camera (or image entity) through its REST proxy, fetched without blocking the worker. */
final readonly class HomeAssistantCamera implements Camera
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function snapshot(string $entityId): ?string
    {
        if (preg_match('/^(camera|image)\.[a-z0-9_]+$/', $entityId) !== 1) {
            return null;
        }
        $proxy = str_starts_with($entityId, 'image.') ? 'image_proxy' : 'camera_proxy';
        $request = new Request(Env::homeAssistantUrl() . "/api/{$proxy}/{$entityId}");
        $request->setHeader('Authorization', 'Bearer ' . Env::homeAssistantToken());
        $request->setTransferTimeout(10);
        $request->setBodySizeLimit(5 * 1024 * 1024);
        try {
            $response = HttpClientBuilder::buildDefault()->request($request);
            $body = $response->getBody()->buffer();
            if ($response->getStatus() !== 200 || $body === '') {
                $this->logger->warning('Camera snapshot failed', ['camera' => $entityId, 'status' => $response->getStatus()]);

                return null;
            }

            return $body;
        } catch (\Throwable $error) {
            $this->logger->warning('Camera snapshot failed', ['camera' => $entityId, 'error' => $error->getMessage()]);

            return null;
        }
    }
}
