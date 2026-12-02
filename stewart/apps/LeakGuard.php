<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Notifier;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\State\StateChange;

/** Water on the floor: close every water valve at once, then tell someone. */
#[Automation(id: 'leak-guard')]
final readonly class LeakGuard implements App
{
    public function __construct(
        private HaContext $ha,
        private Notifier $notifier,
        private string $sensor = 'binary_sensor.basement_floor_wet',
        private string $valves = 'valve.*',
    ) {}

    public function initialize(): void
    {
        $this->ha->watchStateChanges($this->sensor)->whenChangedTo('on')->subscribe(function (StateChange $change): void {
            $open = [];
            foreach ($this->ha->listStates($this->valves) as $valve) {
                if ($valve->state !== 'closed') {
                    $open[] = $valve->entityId->value;
                }
            }
            if ($open !== []) {
                $this->ha->callAction('valve.close_valve', [], ActionTarget::forEntities(...$open));
            }
            $this->notifier->send(\sprintf('💧 Water detected in the basement. I closed %d valve(s).', \count($open)), [
                '📋 House status' => 'status',
            ]);
        });
    }
}
