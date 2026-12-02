<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Notifier;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\Mqtt\Mqtt;
use Stewart\Contracts\Mqtt\MqttMessage;
use Stewart\Contracts\Schedule\ScheduledTask;
use Stewart\Contracts\Schedule\Scheduler;
use Stewart\Contracts\Time\Duration;

/**
 * A Zigbee smart plug under the washing machine (Zigbee2MQTT reports {"power": watts}): when it has been running and
 * then stays almost idle for a few minutes, the laundry is done.
 */
#[Automation(id: 'washer-done')]
final class WasherDone implements App
{
    private bool $running = false;

    private ?ScheduledTask $pending = null;

    public function __construct(
        private readonly Mqtt $mqtt,
        private readonly Scheduler $scheduler,
        private readonly Notifier $notifier,
        private readonly string $topic = 'zigbee2mqtt/washing_machine_plug',
        private readonly float $runningAbove = 20.0,
        private readonly float $idleBelow = 5.0,
        private readonly string $idleFor = '3m',
    ) {}

    public function initialize(): void
    {
        $this->mqtt->watchMessages($this->topic)->subscribe(function (MqttMessage $message): void {
            $payload = $message->decodeJsonPayload();
            if (!is_array($payload) || !is_numeric($payload['power'] ?? null)) {
                return;
            }
            $watts = (float) $payload['power'];
            if ($watts > $this->runningAbove) {
                $this->running = true;
                $this->pending?->cancel();
                $this->pending = null;
            } elseif ($this->running && $watts < $this->idleBelow && $this->pending === null) {
                $this->pending = $this->scheduler->runAfter(Duration::parse($this->idleFor), function (): void {
                    $this->running = false;
                    $this->pending = null;
                    $this->notifier->send('🧺 The washing machine is done.');
                });
            }
        });
    }
}
