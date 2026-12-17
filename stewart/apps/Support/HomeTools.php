<?php

declare(strict_types=1);

namespace Automations\Support;

use Anthropic\Beta\Messages\BetaTool;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\HaContext;

/**
 * What the assistant (and the bot's buttons) may do in the house. Anything that lets someone in - unlocking a door,
 * opening the garage or the gate - is never done directly: it comes back as a button the owner taps to confirm.
 *
 * "Lets someone in" is: unlock on any lock; open on a cover Home Assistant classes as a door, garage or gate; open, or
 * switching on, a cover or a switch (a gate relay) whose entity_id names a door, garage or gate, in English or in
 * Portuguese; and any opening action on the entities listed in CONFIRM_ENTITIES (comma-separated, in .env).
 */
final readonly class HomeTools
{
    /** domain => actions allowed */
    private const array ACTIONS = [
        'light' => ['turn_on', 'turn_off', 'toggle'],
        'switch' => ['turn_on', 'turn_off', 'toggle'],
        'fan' => ['turn_on', 'turn_off', 'toggle'],
        'lock' => ['lock', 'unlock'],
        'cover' => ['open_cover', 'close_cover', 'stop_cover'],
        'valve' => ['open_valve', 'close_valve'],
        'climate' => ['turn_on', 'turn_off', 'set_temperature'],
    ];

    private const array OPENING_ACTIONS = ['unlock', 'open_cover', 'open_valve', 'turn_on', 'toggle'];

    private const array ENTRY_COVER_CLASSES = ['door', 'garage', 'gate'];

    // entity_ids are ASCII: Home Assistant turns "Portão" into "portao" and "Porta social" into "porta_social"
    // ("garagem" contains "garage").
    private const string ENTRY_NAME = '/garage|gate|door|portao|portoes|porta/';

    /** @var list<string> */
    private array $confirmEntities;

    /** @param list<string>|null $confirmEntities null reads CONFIRM_ENTITIES */
    public function __construct(private HaContext $ha, ?array $confirmEntities = null)
    {
        $this->confirmEntities = array_values(array_filter(
            array_map(static fn (string $id): string => strtolower(trim($id)), $confirmEntities ?? explode(',', Env::get('CONFIRM_ENTITIES'))),
            static fn (string $id): bool => $id !== '',
        ));
    }

    /** @return list<BetaTool> Claude tool definitions */
    public function definitions(): array
    {
        $actions = array_values(array_unique(array_merge(...array_values(self::ACTIONS))));

        return [
            BetaTool::with(
                name: 'list_devices',
                description: 'Lists the devices of the house with their current state: lights, switches, fans, locks, '
                    . 'covers (windows, blinds, garage door, gate), valves, thermostats and sensors. Call it before acting '
                    . 'when you are not sure of an entity_id.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'domain' => [
                            'type' => ['string', 'null'],
                            'enum' => [...array_keys(self::ACTIONS), 'sensor', 'binary_sensor', null],
                            'description' => 'Only this kind of device; null for all.',
                        ],
                    ],
                    'required' => ['domain'],
                    'additionalProperties' => false,
                ],
                strict: true,
            ),
            BetaTool::with(
                name: 'control_device',
                description: 'Runs one action on one device. turn_on/turn_off/toggle for light, switch, fan and climate; '
                    . 'lock/unlock for locks; open_cover/close_cover/stop_cover for covers; open_valve/close_valve for '
                    . 'valves; set_temperature (value in °C) for climate; turn_on on a light takes an optional brightness '
                    . 'in percent as value. Unlocking and opening the garage or gate need the owner to confirm: the result '
                    . 'says so, and you tell the owner to tap the button.',
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'entity_id' => ['type' => 'string', 'description' => 'For example light.kitchen_lights.'],
                        'action' => ['type' => 'string', 'enum' => $actions],
                        'value' => ['type' => ['number', 'null'], 'description' => 'Temperature or brightness percent; null otherwise.'],
                    ],
                    'required' => ['entity_id', 'action', 'value'],
                    'additionalProperties' => false,
                ],
                strict: true,
            ),
        ];
    }

    /**
     * @param array<array-key, mixed> $input
     *
     * @return array{text: string, confirm: array<string, string>}
     */
    public function execute(string $tool, array $input): array
    {
        return match ($tool) {
            'list_devices' => ['text' => $this->listDevices(is_string($input['domain'] ?? null) ? $input['domain'] : null), 'confirm' => []],
            'control_device' => $this->control(
                is_string($input['entity_id'] ?? null) ? $input['entity_id'] : '',
                is_string($input['action'] ?? null) ? $input['action'] : '',
                is_int($input['value'] ?? null) || is_float($input['value'] ?? null) ? (float) $input['value'] : null,
            ),
            default => ['text' => "Unknown tool {$tool}.", 'confirm' => []],
        };
    }

    public function listDevices(?string $domain = null): string
    {
        $lines = [];
        foreach ($this->ha->listStates() as $entity) {
            $id = $entity->entityId->value;
            $entityDomain = $entity->getDomain();
            if (!isset(self::ACTIONS[$entityDomain]) && !\in_array($entityDomain, ['sensor', 'binary_sensor'], true)) {
                continue;
            }
            if ($domain !== null && $entityDomain !== $domain) {
                continue;
            }
            $attributes = $entity->attributes;
            $extra = array_filter([
                isset($attributes['brightness']) && is_numeric($attributes['brightness']) ? 'brightness ' . round((float) $attributes['brightness'] / 2.55) . '%' : null,
                isset($attributes['current_temperature']) && is_scalar($attributes['current_temperature']) ? 'now ' . $attributes['current_temperature'] . '°' : null,
                isset($attributes['temperature']) && is_scalar($attributes['temperature']) ? 'target ' . $attributes['temperature'] . '°' : null,
                isset($attributes['unit_of_measurement']) && is_string($attributes['unit_of_measurement']) ? $attributes['unit_of_measurement'] : null,
            ]);
            $name = is_string($attributes['friendly_name'] ?? null) ? $attributes['friendly_name'] : $id;
            $lines[] = "{$id} | {$name} | {$entity->state}" . ($extra === [] ? '' : ' | ' . implode(', ', $extra));
        }

        return $lines === [] ? 'No devices.' : implode("\n", $lines);
    }

    /** @return array{text: string, confirm: array<string, string>} */
    public function control(string $entityId, string $action, ?float $value = null, bool $confirmed = false): array
    {
        $domain = strstr($entityId, '.', true);
        $state = preg_match('/^[a-z_]+\.[a-z0-9_]+$/', $entityId) === 1 ? $this->ha->getState($entityId) : null;
        if ($domain === false || $state === null || !\in_array($action, self::ACTIONS[$domain] ?? [], true)) {
            return ['text' => "Cannot {$action} {$entityId}: unknown device or action not allowed.", 'confirm' => []];
        }
        $name = is_string($state->attributes['friendly_name'] ?? null) ? $state->attributes['friendly_name'] : $entityId;

        if (!$confirmed && $this->needsConfirmation($entityId, $domain, $action, $state->attributes['device_class'] ?? null)) {
            [$label, $verb] = match ($action) {
                'unlock' => ['Unlock', 'unlock'],
                'turn_on' => ['Turn on', 'on'],
                'toggle' => ['Switch', 'toggle'],
                default => ['Open', 'open'],
            };

            return [
                'text' => "Not done: {$action} on {$name} needs the owner's confirmation. A confirmation button was shown to the owner.",
                'confirm' => ["✅ {$label} {$name}" => "{$verb}!:{$entityId}"],
            ];
        }

        $data = match (true) {
            $action === 'set_temperature' && $value !== null => ['temperature' => $value],
            $action === 'turn_on' && $domain === 'light' && $value !== null => ['brightness_pct' => max(1, min(100, (int) round($value)))],
            default => [],
        };
        if ($action === 'set_temperature' && $value === null) {
            return ['text' => 'set_temperature needs a value.', 'confirm' => []];
        }
        $this->ha->callAction("{$domain}.{$action}", $data, ActionTarget::forEntities($entityId));

        return ['text' => "Done: {$action} on {$name}.", 'confirm' => []];
    }

    /**
     * A button verb from Telegram (toggle, on, off, lock, unlock, open, close; "!" = already confirmed). An action that
     * needs the owner's confirmation comes back with the confirmation button, like the assistant's.
     *
     * @return array{text: string, confirm: array<string, string>}
     */
    public function runButton(string $verb, string $entityId): array
    {
        $confirmed = str_ends_with($verb, '!');
        $verb = rtrim($verb, '!');
        $domain = strstr($entityId, '.', true) ?: '';
        $action = match ($verb) {
            'on' => 'turn_on',
            'off' => 'turn_off',
            'open' => "open_{$domain}",
            'close' => "close_{$domain}",
            default => $verb,
        };

        return $this->control($entityId, $action, null, $confirmed);
    }

    private function needsConfirmation(string $entityId, string $domain, string $action, mixed $deviceClass): bool
    {
        if ($action === 'unlock' || (\in_array($action, self::OPENING_ACTIONS, true) && \in_array($entityId, $this->confirmEntities, true))) {
            return true;
        }

        return match ($domain) {
            'cover' => $action === 'open_cover'
                && (\in_array($deviceClass, self::ENTRY_COVER_CLASSES, true) || preg_match(self::ENTRY_NAME, $entityId) === 1),
            'switch' => \in_array($action, ['turn_on', 'toggle'], true) && preg_match(self::ENTRY_NAME, $entityId) === 1,
            default => false,
        };
    }
}
