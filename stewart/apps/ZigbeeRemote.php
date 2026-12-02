<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Camera;
use Automations\Support\Notifier;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\Mqtt\Mqtt;
use Stewart\Contracts\Mqtt\MqttMessage;

/**
 * A real Zigbee button through Zigbee2MQTT, read straight from MQTT: one press toggles the living room, two presses
 * turn every light off, a long press rings the "doorbell" with a camera photo. Any button that reports
 * {"action": "single" | "double" | "hold"} works (Aqara, IKEA, Tuya…).
 */
#[Automation(id: 'zigbee-remote')]
final readonly class ZigbeeRemote implements App
{
    public function __construct(
        private HaContext $ha,
        private Mqtt $mqtt,
        private Notifier $notifier,
        private Camera $camera,
        private string $topic = 'zigbee2mqtt/living_room_button',
        private string $light = 'light.living_room_rgbww_lights',
        private string $cameraEntity = 'image.front_door_camera',
    ) {}

    public function initialize(): void
    {
        $this->mqtt->watchMessages($this->topic)->subscribe(function (MqttMessage $message): void {
            $payload = $message->decodeJsonPayload();
            $action = is_array($payload) && is_string($payload['action'] ?? null) ? $payload['action'] : '';
            match ($action) {
                'single' => $this->ha->callAction('light.toggle', [], ActionTarget::forEntities($this->light)),
                'double' => $this->allLightsOff(),
                'hold', 'long' => $this->notifier->send('🔔 Someone is at the door.', ['📷 Another photo' => 'camera', '👍 OK' => 'dismiss'], $this->camera->snapshot($this->cameraEntity)),
                default => null,
            };
        });
    }

    private function allLightsOff(): void
    {
        $on = [];
        foreach ($this->ha->listStates('light.*') as $light) {
            if ($light->state === 'on') {
                $on[] = $light->entityId->value;
            }
        }
        $on !== [] && $this->ha->callAction('light.turn_off', [], ActionTarget::forEntities(...$on));
    }
}
