<?php

declare(strict_types=1);

namespace Automations\Support;

/** Reads settings from .env (Stewart loads it into $_ENV) or the process environment. */
final class Env
{
    public static function get(string $name, string $default = ''): string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }

    /** Stewart's Home Assistant token, from STEWART_HOME_ASSISTANT__TOKEN or the file STEWART_HOME_ASSISTANT__TOKEN_FILE names. */
    public static function homeAssistantToken(): string
    {
        $token = self::get('STEWART_HOME_ASSISTANT__TOKEN');
        $file = self::get('STEWART_HOME_ASSISTANT__TOKEN_FILE');
        if ($token === '' && $file !== '' && is_readable($file)) {
            $token = trim((string) file_get_contents($file));
        }

        return $token;
    }

    /** Home Assistant's REST base URL, derived from Stewart's WebSocket URL. */
    public static function homeAssistantUrl(): string
    {
        $url = self::get('STEWART_HOME_ASSISTANT__URL', 'ws://127.0.0.1:8123/api/websocket');

        return preg_replace('#^ws(s?)://([^/]+).*$#', 'http$1://$2', $url) ?? $url;
    }
}
