<?php

declare(strict_types=1);

namespace Automations\Support;

interface Camera
{
    /** A JPEG/PNG still of a Home Assistant camera or image entity, or null when it is unavailable. */
    public function snapshot(string $entityId): ?string;
}
