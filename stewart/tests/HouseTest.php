<?php

declare(strict_types=1);

namespace Automations\Tests;

use Automations\Dashboard;
use Automations\Support\Camera;
use Automations\Support\HomeTools;
use Automations\Support\Notifier;
use Automations\Tests\Support\FakeCamera;
use Automations\Tests\Support\RecordingNotifier;
use Automations\VacationMode;
use Automations\WasherDone;
use Automations\ZigbeeRemote;
use PHPUnit\Framework\TestCase;
use Stewart\Contracts\Mqtt\MqttMessage;
use Stewart\Contracts\Time\Duration;
use Stewart\Testing\App\AppHarness;

final class HouseTest extends TestCase
{
    private RecordingNotifier $notifier;

    private function harness(string $at): AppHarness
    {
        $harness = new AppHarness(new \DateTimeImmutable($at));
        $this->notifier = new RecordingNotifier();
        $harness->provideService(Notifier::class, $this->notifier);
        $harness->provideService(Camera::class, new FakeCamera());

        return $harness;
    }

    /** @return list<string> */
    private static function actions(AppHarness $harness): array
    {
        return array_values(array_map(static fn ($call): string => "{$call->domain}.{$call->action}", iterator_to_array($harness->ha->calls)));
    }

    public function testVacationModeLocksArmsAndReportsWithAPhoto(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('lock.kitchen_door', 'unlocked');
        $harness->ha->seedState('lock.front_door', 'locked', ['friendly_name' => 'Front Door']);
        $harness->ha->seedState('alarm_control_panel.security', 'disarmed');
        $harness->startApp(VacationMode::class);

        $harness->entities->requireSwitch('vacation_mode')->pushTurnOn();
        self::assertSame(['lock.lock', 'alarm_control_panel.alarm_arm_away'], self::actions($harness));
        self::assertStringContainsString('Vacation mode on', $this->notifier->sent[0]['text']);

        $harness->ha->pushState('lock.front_door', 'unlocked', ['friendly_name' => 'Front Door']);
        self::assertStringContainsString('Opened — Front Door', $this->notifier->sent[1]['text']);
        self::assertSame('jpeg of image.front_door_camera', $this->notifier->sent[1]['photo']);
    }

    public function testVacationModeOffIgnoresTheDoors(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('lock.front_door', 'locked');
        $harness->startApp(VacationMode::class);

        $harness->ha->pushState('lock.front_door', 'unlocked');

        self::assertSame([], $this->notifier->sent);
    }

    public function testToolsAskBeforeLettingSomeoneIn(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('lock.front_door', 'locked', ['friendly_name' => 'Front Door']);
        $harness->ha->seedState('light.kitchen_lights', 'off');
        $tools = new HomeTools($harness->ha);

        $unlock = $tools->execute('control_device', ['entity_id' => 'lock.front_door', 'action' => 'unlock', 'value' => null]);
        self::assertStringStartsWith('Not done', $unlock['text']);
        self::assertSame(['✅ Unlock Front Door' => 'unlock!:lock.front_door'], $unlock['confirm']);
        self::assertSame([], self::actions($harness));

        $tools->runButton('unlock!', 'lock.front_door');
        $tools->execute('control_device', ['entity_id' => 'light.kitchen_lights', 'action' => 'turn_on', 'value' => 40]);
        self::assertSame(['lock.unlock', 'light.turn_on'], self::actions($harness));
        self::assertSame(['brightness_pct' => 40], $harness->ha->getLastCall()->data);

        $refused = $tools->execute('control_device', ['entity_id' => 'light.kitchen_lights', 'action' => 'unlock', 'value' => null]);
        self::assertStringStartsWith('Cannot', $refused['text']);
        self::assertStringContainsString('light.kitchen_lights | light.kitchen_lights | off', $tools->listDevices('light'));
    }

    public function testZigbeeButtonPresses(): void
    {
        $harness = $this->harness('2026-12-02 20:00');
        $harness->ha->seedState('light.living_room_rgbww_lights', 'off');
        $harness->ha->seedState('light.kitchen_lights', 'on');
        $harness->startApp(ZigbeeRemote::class);
        $topic = 'zigbee2mqtt/living_room_button';

        $harness->mqtt->pushMessage(new MqttMessage($topic, '{"action":"single"}'));
        $harness->mqtt->pushMessage(new MqttMessage($topic, '{"action":"double"}'));
        $harness->mqtt->pushMessage(new MqttMessage($topic, '{"action":"hold"}'));

        self::assertSame(['light.toggle', 'light.turn_off'], self::actions($harness));
        self::assertStringContainsString('at the door', $this->notifier->sent[0]['text']);
        self::assertNotNull($this->notifier->sent[0]['photo']);
    }

    public function testWasherIsDoneAfterStayingIdle(): void
    {
        $harness = $this->harness('2026-12-02 10:00');
        $harness->startApp(WasherDone::class, ['idleFor' => '3m']);
        $plug = static fn (int $watts) => new MqttMessage('zigbee2mqtt/washing_machine_plug', "{\"power\":{$watts}}");

        $harness->mqtt->pushMessage($plug(450));
        $harness->mqtt->pushMessage($plug(2));
        $harness->advanceTime(Duration::minutes(1));
        $harness->mqtt->pushMessage($plug(300)); // still spinning: not done
        $harness->advanceTime(Duration::minutes(5));
        self::assertCount(0, $this->notifier->sent);

        $harness->mqtt->pushMessage($plug(1));
        $harness->advanceTime(Duration::minutes(4));
        self::assertCount(1, $this->notifier->sent);
        self::assertSame('🧺 The washing machine is done.', $this->notifier->sent[0]['text']);
    }

    public function testDashboardShowsDevicesNotNoise(): void
    {
        $harness = $this->harness('2026-12-02 10:00');
        $harness->ha->seedState('light.kitchen_lights', 'on', ['friendly_name' => 'Kitchen', 'brightness' => 255]);
        $harness->ha->seedState('sensor.outside_temperature', '15.6', ['unit_of_measurement' => '°C']);
        $harness->ha->seedState('sensor.outside_temperature_battery', '12');
        $harness->ha->seedState('sun.sun', 'above_horizon');
        $dashboard = $harness->startApp(Dashboard::class, ['listen' => '127.0.0.1:0']);
        self::assertInstanceOf(Dashboard::class, $dashboard);

        $ids = array_column($dashboard->snapshot(), 'id');
        self::assertSame(['light.kitchen_lights', 'sensor.outside_temperature'], $ids);
        self::assertSame(100, $dashboard->snapshot()[0]['brightness']);
        $harness->stopApp();
    }
}
