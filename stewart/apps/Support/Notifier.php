<?php

declare(strict_types=1);

namespace Automations\Support;

/** Where automations tell people what happened. */
interface Notifier
{
    /**
     * @param array<string, string> $buttons label => action, e.g. ['🔒 Lock it' => 'lock:lock.front_door']
     * @param ?string $photo JPEG/PNG bytes sent with the alert
     */
    public function send(string $text, array $buttons = [], ?string $photo = null): void;
}
