<?php

declare(strict_types=1);

namespace Automations\Tests;

use Anthropic\Client;
use Anthropic\RequestOptions;
use Automations\Support\AmpHttpDiscovery;
use Automations\Support\HomeAgent;
use Automations\Support\HomeTools;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Stewart\Testing\App\AppHarness;

/** The whole Claude tool loop against canned API answers: no key and no network needed. */
final class HomeAgentTest extends TestCase
{
    public function testClaudeTurnsARequestIntoActionsAndAsksBeforeUnlocking(): void
    {
        $api = new class implements ClientInterface {
            /** @var list<array<string, mixed>> */
            public array $requests = [];

            /** @var list<array<string, mixed>> */
            public array $answers = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $body = json_decode((string) $request->getBody(), true);
                $this->requests[] = is_array($body) ? $body : [];

                return new Response(200, ['content-type' => 'application/json'], json_encode(array_shift($this->answers), JSON_THROW_ON_ERROR));
            }
        };
        $message = static fn (string $stop, array $content): array => [
            'id' => 'msg_' . bin2hex(random_bytes(4)), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ];
        $api->answers = [
            $message('tool_use', [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'control_device', 'input' => ['entity_id' => 'light.kitchen_lights', 'action' => 'turn_off', 'value' => null]],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'control_device', 'input' => ['entity_id' => 'lock.front_door', 'action' => 'unlock', 'value' => null]],
            ]),
            $message('end_turn', [['type' => 'text', 'text' => 'Kitchen lights off. Tap the button to unlock the front door.']]),
        ];

        $harness = new AppHarness();
        $harness->ha->seedState('light.kitchen_lights', 'on');
        $harness->ha->seedState('lock.front_door', 'locked', ['friendly_name' => 'Front Door']);
        AmpHttpDiscovery::register();
        $factory = new Psr17Factory();
        $claude = new Client(apiKey: 'test', requestOptions: RequestOptions::with(
            maxRetries: 0, transporter: $api, uriFactory: $factory, streamFactory: $factory, requestFactory: $factory,
        ));
        $agent = new HomeAgent(new HomeTools($harness->ha), new NullLogger(), $claude);

        $reply = $agent->ask('turn off the kitchen and open the front door');

        self::assertSame('Kitchen lights off. Tap the button to unlock the front door.', $reply['text']);
        self::assertSame(['✅ Unlock Front Door' => 'unlock!:lock.front_door'], $reply['confirm']);
        self::assertCount(1, $harness->ha->calls); // the light; the door waits for the button
        self::assertSame('turn_off', $harness->ha->getLastCall()->action);

        self::assertSame('claude-opus-5-5', $api->requests[0]['model']);
        self::assertSame('default', $api->requests[0]['fallbacks']);
        $second = $api->requests[1]['messages'];
        self::assertIsArray($second);
        self::assertSame('sig-1', $second[1]['content'][0]['signature'], 'the thinking block goes back unchanged');
        self::assertSame('tool_result', $second[2]['content'][1]['type']);
        self::assertStringStartsWith('Not done', $second[2]['content'][1]['content']);
    }
}
