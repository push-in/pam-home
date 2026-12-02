<?php

declare(strict_types=1);

namespace Automations\Support;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Pam\Telegram\Exception\TransportException;
use Pam\Telegram\Transport\Response;
use Pam\Telegram\Transport\Transport;

/**
 * pam-telegram over amphp/http-client: a Bot API call suspends the current fiber instead of blocking the worker,
 * so the bot, the automations and the dashboard share one event loop.
 */
final readonly class AmpTelegramTransport implements Transport
{
    private HttpClient $http;

    public function __construct(?HttpClient $http = null)
    {
        $this->http = $http ?? (new HttpClientBuilder())->followRedirects(0)->build();
    }

    public function request(string $method, string $url, array $headers, string $body, float $timeout, int $maxResponseBytes): Response
    {
        $request = new Request($url, $method === '' ? 'GET' : $method, $body);
        foreach ($headers as $name => $value) {
            $name !== '' && $request->setHeader($name, $value);
        }
        $request->setTcpConnectTimeout(min(10.0, $timeout));
        $request->setTlsHandshakeTimeout(min(10.0, $timeout));
        $request->setTransferTimeout($timeout);
        $request->setInactivityTimeout($timeout);
        $request->setBodySizeLimit($maxResponseBytes);

        try {
            $response = $this->http->request($request);

            return new Response($response->getStatus(), $response->getBody()->buffer());
        } catch (\Throwable $error) {
            // Never put the URL in the message: it carries the bot token.
            throw new TransportException('Bot API request failed (' . $error::class . ').', 0);
        }
    }
}
