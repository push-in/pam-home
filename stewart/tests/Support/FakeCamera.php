<?php

declare(strict_types=1);

namespace Automations\Tests\Support;

use Automations\Support\Camera;

final class FakeCamera implements Camera
{
    public function snapshot(string $entityId): string
    {
        return "jpeg of {$entityId}";
    }
}
