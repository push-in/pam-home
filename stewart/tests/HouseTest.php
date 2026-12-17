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

    public function testGatesRelaysAndPortugueseNamesAskToo(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('cover.portao', 'closed', ['friendly_name' => 'Portão']);
        $harness->ha->seedState('cover.porta_social', 'closed');
        $harness->ha->seedState('cover.side_entrance', 'closed', ['friendly_name' => 'Side entrance', 'device_class' => 'gate']);
        $harness->ha->seedState('cover.hall_window', 'closed', ['device_class' => 'window']);
        $harness->ha->seedState('switch.portao', 'off', ['friendly_name' => 'Portão']);
        $harness->ha->seedState('switch.relay_1', 'off', ['friendly_name' => 'Relay 1']);
        $harness->ha->seedState('switch.decorative_lights', 'off');
        $harness->ha->seedState('lock.front_door', 'locked', ['friendly_name' => 'Front Door']);
        $tools = new HomeTools($harness->ha, ['switch.relay_1']);
        $control = static fn (string $id, string $action): array => $tools->execute('control_device', ['entity_id' => $id, 'action' => $action, 'value' => null]);

        self::assertSame(['✅ Open Portão' => 'open!:cover.portao'], $control('cover.portao', 'open_cover')['confirm']);
        self::assertSame(['✅ Open cover.porta_social' => 'open!:cover.porta_social'], $control('cover.porta_social', 'open_cover')['confirm']);
        self::assertSame(['✅ Open Side entrance' => 'open!:cover.side_entrance'], $control('cover.side_entrance', 'open_cover')['confirm']);
        self::assertSame(['✅ Turn on Portão' => 'on!:switch.portao'], $control('switch.portao', 'turn_on')['confirm']);
        self::assertSame(['✅ Switch Portão' => 'toggle!:switch.portao'], $control('switch.portao', 'toggle')['confirm']);
        self::assertSame(['✅ Turn on Relay 1' => 'on!:switch.relay_1'], $control('switch.relay_1', 'turn_on')['confirm']);
        self::assertSame([], self::actions($harness));

        // Closing, switching off and things that let nobody in run directly.
        self::assertSame([], $control('cover.hall_window', 'open_cover')['confirm']);
        self::assertSame([], $control('switch.decorative_lights', 'turn_on')['confirm']);
        self::assertSame([], $control('switch.relay_1', 'turn_off')['confirm']);
        self::assertSame([], $control('cover.portao', 'close_cover')['confirm']);
        self::assertSame(['cover.open_cover', 'switch.turn_on', 'switch.turn_off', 'cover.close_cover'], self::actions($harness));

        // A panel tap gets the confirmation button too; the confirmed tap runs.
        self::assertSame(['✅ Switch Portão' => 'toggle!:switch.portao'], $tools->runButton('toggle', 'switch.portao')['confirm']);
        self::assertSame(['✅ Unlock Front Door' => 'unlock!:lock.front_door'], $tools->runButton('unlock', 'lock.front_door')['confirm']);
        self::assertSame('Done: toggle on Portão.', $tools->runButton('toggle!', 'switch.portao')['text']);
        self::assertSame('Done: turn_on on Relay 1.', $tools->runButton('on!', 'switch.relay_1')['text']);
        self::assertSame(['switch.toggle', 'switch.turn_on'], \array_slice(self::actions($harness), -2));
    }

    public function testConfirmEntitiesComeFromTheEnvironment(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('switch.relay_2', 'off');
        $_ENV['CONFIRM_ENTITIES'] = ' Switch.Relay_2 , ,cover.unused ';
        try {
            $tools = new HomeTools($harness->ha);
        } finally {
            unset($_ENV['CONFIRM_ENTITIES']);
        }

        self::assertSame(['✅ Turn on switch.relay_2' => 'on!:switch.relay_2'], $tools->control('switch.relay_2', 'turn_on')['confirm']);
        self::assertSame([], (new HomeTools($harness->ha))->control('switch.relay_2', 'turn_on')['confirm']);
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

    public function testDashboardAnswersOnlyItsOwnHostNames(): void
    {
        $harness = $this->harness('2026-12-02 10:00');
        $harness->ha->seedState('lock.front_door', 'locked');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $port = (int) substr((string) stream_socket_get_name($probe, false), \strlen('127.0.0.1:'));
        fclose($probe);
        $harness->startApp(Dashboard::class, ['listen' => "127.0.0.1:{$port}", 'allowedHosts' => ["pam-home.lan:{$port}", ' Home.Example.com ']]);

        $status = static function (string $host, string $path = '/api/states') use ($port): string {
            $socket = \Amp\Socket\connect("tcp://127.0.0.1:{$port}");
            $socket->write("GET {$path} HTTP/1.1\r\nHost: {$host}\r\nConnection: close\r\n\r\n");
            $response = \Amp\ByteStream\buffer($socket);

            return substr($response, 9, 3) . (str_contains($response, 'lock.front_door') ? ' house' : '');
        };

        try {
            // A page that rebinds its own name to 127.0.0.1 reads nothing, on any path.
            self::assertSame('421', $status("attacker.example:{$port}"));
            self::assertSame('421', $status("attacker.example:{$port}", '/camera'));
            self::assertSame('421', $status("attacker.example:{$port}", '/events'));
            self::assertSame('421', $status('pam-home.lan:' . ($port === 65535 ? 65534 : $port + 1))); // the LAN name on another port
            self::assertSame('421', $status('localhost.attacker.example'));
            self::assertSame('421', $status('attacker.example'));

            self::assertSame('200 house', $status("127.0.0.1:{$port}"));
            self::assertSame('200 house', $status("LOCALHOST:{$port}"));
            self::assertSame('200 house', $status('[::1]:9099')); // a remapped Docker port
            self::assertSame('200 house', $status("pam-home.lan:{$port}"));
            self::assertSame('200 house', $status('home.example.com'));
            self::assertSame('404', $status("127.0.0.1:{$port}", '/nothing'));
        } finally {
            $harness->stopApp();
        }
    }
}
