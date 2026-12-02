<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Camera;
use Automations\Support\Notifier;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\Exposure\Command\SwitchCommand;
use Stewart\Contracts\Exposure\EntityExposure;
use Stewart\Contracts\Exposure\ExposedSwitch;
use Stewart\Contracts\Exposure\SwitchConfig;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\Schedule\Scheduler;
use Stewart\Contracts\State\StateChange;
use Stewart\Contracts\Sun\SunCalendar;
use Stewart\Contracts\Time\Duration;

/**
 * A "Vacation mode" switch that Stewart creates in Home Assistant. On: alarm armed, doors locked, lights that come and
 * go after sunset as if someone were home, and any door or movement reported with a camera photo. Off: back to normal.
 */
#[Automation(id: 'vacation-mode')]
final class VacationMode implements App
{
    private ExposedSwitch $switch;

    public function __construct(
        private readonly HaContext $ha,
        private readonly EntityExposure $entities,
        private readonly Scheduler $scheduler,
        private readonly SunCalendar $sun,
        private readonly Notifier $notifier,
        private readonly Camera $camera,
        private readonly string $alarm = 'alarm_control_panel.security',
        private readonly string $alarmCode = '1234',
        private readonly string $presenceLights = 'light.living_room_rgbww_lights,light.kitchen_lights,light.office_rgbw_lights',
        private readonly string $presenceEnds = '23:30',
        private readonly string $watch = 'lock.*,binary_sensor.movement_backyard',
        private readonly string $cameraEntity = 'image.front_door_camera',
    ) {}

    public function initialize(): void
    {
        $this->switch = $this->entities->exposeSwitch('vacation_mode', new SwitchConfig(name: 'Vacation mode', icon: 'mdi:airplane'));
        $this->switch->watchCommands()->subscribe(function (SwitchCommand $command): void {
            $command->isTurnOn() ? $this->leave() : $this->arrive();
        });

        $this->scheduler->runEvery(Duration::minutes(20), $this->simulatePresence(...));

        foreach (explode(',', $this->watch) as $selector) {
            $this->ha->watchStateChanges(trim($selector))->subscribe($this->report(...));
        }
    }

    public function isOn(): bool
    {
        return $this->switch->getValue() === true;
    }

    private function leave(): void
    {
        $locks = $this->idsIn('lock.*', 'unlocked');
        $locks !== [] && $this->ha->callAction('lock.lock', [], ActionTarget::forEntities(...$locks));
        $this->ha->callAction('alarm_control_panel.alarm_arm_away', ['code' => $this->alarmCode], ActionTarget::forEntities($this->alarm));
        $this->notifier->send(\sprintf(
            "✈️ Vacation mode on: alarm armed, %d door(s) locked. After sunset I'll turn lights on and off as if you were home.",
            \count($locks),
        ));
    }

    private function arrive(): void
    {
        $this->ha->callAction('alarm_control_panel.alarm_disarm', ['code' => $this->alarmCode], ActionTarget::forEntities($this->alarm));
        $this->notifier->send('🏡 Welcome back! Vacation mode off, alarm disarmed.');
    }

    private function simulatePresence(): void
    {
        if (!$this->isOn() || $this->sun->isSunUp()) {
            return;
        }
        $lights = array_map('trim', explode(',', $this->presenceLights));
        $lateNight = date('H:i') >= $this->presenceEnds || date('H:i') < '05:00';
        if ($lateNight) {
            $this->ha->callAction('light.turn_off', [], ActionTarget::forEntities(...$lights));

            return;
        }
        // One light on at a time, a different room every 20 minutes.
        $on = $lights[random_int(0, \count($lights) - 1)];
        $this->ha->callAction('light.turn_off', [], ActionTarget::forEntities(...array_values(array_diff($lights, [$on]))));
        $this->ha->callAction('light.turn_on', [], ActionTarget::forEntities($on));
    }

    private function report(StateChange $change): void
    {
        $to = $change->to?->state;
        if (!$this->isOn() || $change->from === null || $this->ha->wasCausedByStewart($change) || !\in_array($to, ['unlocked', 'open', 'on'], true)) {
            return;
        }
        $name = $change->to->attributes['friendly_name'] ?? $change->entityId->value;
        $what = $change->entityId->value === 'binary_sensor.movement_backyard' ? 'Movement' : 'Opened';
        $buttons = str_starts_with($change->entityId->value, 'lock.') ? ['🔒 Lock it' => "lock:{$change->entityId->value}"] : [];
        $this->notifier->send(
            "🚨 Vacation mode: {$what} — {$name}.",
            $buttons + ['📷 Another photo' => 'camera', '👍 OK' => 'dismiss'],
            $this->camera->snapshot($this->cameraEntity),
        );
    }

    /** @return list<string> */
    private function idsIn(string $selector, string $state): array
    {
        $ids = [];
        foreach ($this->ha->listStates($selector) as $entity) {
            if ($entity->state === $state) {
                $ids[] = $entity->entityId->value;
            }
        }

        return $ids;
    }
}
