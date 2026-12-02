<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Camera;
use Automations\Support\Notifier;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\State\StateChange;
use Stewart\Contracts\Sun\SunCalendar;

/** A door unlocked after dark: light the entrance and ask on Telegram, with a camera photo, whether to lock it again. */
#[Automation(id: 'night-guard')]
final readonly class NightGuard implements App
{
    public function __construct(
        private HaContext $ha,
        private SunCalendar $sun,
        private Notifier $notifier,
        private Camera $camera,
        private string $locks = 'lock.*',
        private string $entranceLight = 'light.entrance_color_white_lights',
        private string $cameraEntity = 'image.front_door_camera',
    ) {}

    public function initialize(): void
    {
        $this->ha->watchStateChanges($this->locks)
            ->filter(fn (StateChange $change): bool => $change->to?->state === 'unlocked' && \in_array($change->from?->state, ['locked', 'unlocking'], true))
            ->subscribe(function (StateChange $change): void {
                if ($this->sun->isSunUp() || $this->ha->wasCausedByStewart($change)) {
                    return;
                }
                $this->ha->callAction('light.turn_on', [], ActionTarget::forEntities($this->entranceLight));
                $name = $change->to->attributes['friendly_name'] ?? $change->entityId->value;
                $this->notifier->send("🔓 {$name} was unlocked after dark. I turned on the entrance light.", [
                    '🔒 Lock it' => "lock:{$change->entityId->value}",
                    '👍 It was me' => 'dismiss',
                ], $this->camera->snapshot($this->cameraEntity));
            });
    }
}
