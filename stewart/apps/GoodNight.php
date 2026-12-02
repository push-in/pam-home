<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Notifier;
use Stewart\Contracts\Action\ActionTarget;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\Schedule\Scheduler;

/** Every night: lights off, doors locked, windows closed, and a one-line report. */
#[Automation(id: 'good-night')]
final readonly class GoodNight implements App
{
    public function __construct(
        private HaContext $ha,
        private Scheduler $scheduler,
        private Notifier $notifier,
        private string $at = '23:30',
    ) {}

    public function initialize(): void
    {
        $this->scheduler->runDailyAt($this->at, $this->run(...));
    }

    public function run(): void
    {
        $lights = $this->matching('light.*', 'on');
        $locks = $this->matching('lock.*', 'unlocked');
        $windows = array_filter($this->matching('cover.*', 'open'), static fn (string $id): bool => str_contains($id, 'window'));

        $lights !== [] && $this->ha->callAction('light.turn_off', [], ActionTarget::forEntities(...$lights));
        $locks !== [] && $this->ha->callAction('lock.lock', [], ActionTarget::forEntities(...$locks));
        $windows !== [] && $this->ha->callAction('cover.close_cover', [], ActionTarget::forEntities(...$windows));

        $this->notifier->send(\sprintf(
            '🌙 Good night: %d light(s) off, %d door(s) locked, %d window(s) closed.',
            \count($lights),
            \count($locks),
            \count($windows),
        ));
    }

    /** @return list<string> */
    private function matching(string $selector, string $state): array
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
