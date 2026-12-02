<?php

declare(strict_types=1);

namespace Automations\Tests;

use Automations\GoodNight;
use Automations\LeakGuard;
use Automations\NightGuard;
use Automations\PowerWatch;
use Automations\Support\Camera;
use Automations\Support\Notifier;
use Automations\Tests\Support\FakeCamera;
use Automations\Tests\Support\RecordingNotifier;
use PHPUnit\Framework\TestCase;
use Stewart\Contracts\Time\Duration;
use Stewart\Testing\App\AppHarness;

final class AutomationsTest extends TestCase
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

    public function testNightGuardLightsTheEntranceAndAsksToLock(): void
    {
        $harness = $this->harness('2026-12-02 23:10');
        $harness->ha->seedState('lock.front_door', 'locked', ['friendly_name' => 'Front Door']);
        $harness->startApp(NightGuard::class);

        $harness->ha->pushState('lock.front_door', 'unlocking', ['friendly_name' => 'Front Door']);
        $harness->ha->pushState('lock.front_door', 'unlocked', ['friendly_name' => 'Front Door']);

        $call = $harness->ha->getLastCall();
        self::assertSame(['light', 'turn_on'], [$call->domain, $call->action]);
        self::assertCount(1, $this->notifier->sent);
        self::assertStringContainsString('Front Door was unlocked after dark', $this->notifier->sent[0]['text']);
        self::assertSame('lock:lock.front_door', $this->notifier->sent[0]['buttons']['🔒 Lock it']);
        self::assertSame('jpeg of image.front_door_camera', $this->notifier->sent[0]['photo']);
    }

    public function testNightGuardStaysQuietInDaylight(): void
    {
        $harness = $this->harness('2026-12-02 11:00');
        $harness->ha->seedState('lock.front_door', 'locked');
        $harness->startApp(NightGuard::class);

        $harness->ha->pushState('lock.front_door', 'unlocked');

        self::assertSame([], $this->notifier->sent);
        self::assertCount(0, $harness->ha->calls);
    }

    public function testLeakGuardClosesOnlyOpenValves(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('binary_sensor.basement_floor_wet', 'off');
        $harness->ha->seedState('valve.front_garden', 'open');
        $harness->ha->seedState('valve.orchard', 'closed');
        $harness->startApp(LeakGuard::class);

        $harness->ha->pushState('binary_sensor.basement_floor_wet', 'on');

        $call = $harness->ha->getLastCall();
        self::assertSame(['valve', 'close_valve'], [$call->domain, $call->action]);
        self::assertStringContainsString('closed 1 valve', $this->notifier->sent[0]['text']);
    }

    public function testPowerWatchWaitsForTheHighUseToLast(): void
    {
        $harness = $this->harness('2026-12-02 15:00');
        $harness->ha->seedState('sensor.power_consumption', '100');
        $harness->startApp(PowerWatch::class, ['watts' => 3000.0, 'for' => '2m']);

        $harness->ha->pushState('sensor.power_consumption', '4200');
        $harness->advanceTime(Duration::seconds(30));
        self::assertCount(0, $this->notifier->sent);

        $harness->advanceTime(Duration::minutes(2));
        self::assertCount(1, $this->notifier->sent);
        self::assertSame('off:switch.ac', $this->notifier->sent[0]['buttons']['❄️ Turn the AC off']);
    }

    public function testGoodNightTurnsTheHouseOffAndReports(): void
    {
        $harness = $this->harness('2026-12-02 23:00');
        $harness->ha->seedState('light.kitchen_lights', 'on');
        $harness->ha->seedState('light.bed_light', 'off');
        $harness->ha->seedState('lock.kitchen_door', 'unlocked');
        $harness->ha->seedState('cover.hall_window', 'open');
        $harness->ha->seedState('cover.garage_door', 'open');
        $harness->startApp(GoodNight::class, ['at' => '23:30']);

        $harness->advanceTime(Duration::minutes(31));

        $actions = array_map(static fn ($call): string => "{$call->domain}.{$call->action}", iterator_to_array($harness->ha->calls));
        self::assertSame(['light.turn_off', 'lock.lock', 'cover.close_cover'], $actions);
        self::assertSame('🌙 Good night: 1 light(s) off, 1 door(s) locked, 1 window(s) closed.', $this->notifier->sent[0]['text']);
    }
}
