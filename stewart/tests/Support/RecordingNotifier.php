<?php

declare(strict_types=1);

namespace Automations\Tests\Support;

use Automations\Support\Notifier;

final class RecordingNotifier implements Notifier
{
    /** @var list<array{text: string, buttons: array<string, string>, photo: ?string}> */
    public array $sent = [];

    public function send(string $text, array $buttons = [], ?string $photo = null): void
    {
        $this->sent[] = ['text' => $text, 'buttons' => $buttons, 'photo' => $photo];
    }
}
