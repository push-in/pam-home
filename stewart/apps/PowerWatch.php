<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Notifier;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\State\StateChange;
use Stewart\Contracts\Time\Duration;

/** Power above the limit for a while: warn, with a button to switch the AC off. */
#[Automation(id: 'power-watch')]
final readonly class PowerWatch implements App
{
    public function __construct(
        private HaContext $ha,
        private Notifier $notifier,
        private string $sensor = 'sensor.power_consumption',
        private float $watts = 3000.0,
        private string $for = '2m',
    ) {}

    public function initialize(): void
    {
        $this->ha->watchStateChanges($this->sensor)
            ->whenAbove($this->watts, Duration::parse($this->for))
            ->subscribe(function (StateChange $change): void {
                $this->notifier->send(\sprintf('⚡ The house has been using %s W for %s.', $change->to->state ?? '?', $this->for), [
                    '❄️ Turn the AC off' => 'off:switch.ac',
                    '👍 OK' => 'dismiss',
                ]);
            });
    }
}
