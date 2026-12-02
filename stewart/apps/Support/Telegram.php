<?php

declare(strict_types=1);

namespace Automations\Support;

use Pam\Telegram\Api;

/** The house's Telegram bot, from TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID; null when not configured. */
final class Telegram
{
    private static ?Api $api = null;

    public static function api(): ?Api
    {
        $token = Env::get('TELEGRAM_BOT_TOKEN');
        if ($token === '' || self::chatId() === null) {
            return null;
        }

        return self::$api ??= new Api($token, new AmpTelegramTransport(), sleep: static fn (float $seconds) => \Amp\delay($seconds));
    }

    public static function chatId(): ?int
    {
        $id = Env::get('TELEGRAM_CHAT_ID');

        return preg_match('/^-?\d{1,20}$/', $id) === 1 ? (int) $id : null;
    }

    /** Downloads a file a user sent to the bot (a voice note, a photo). */
    public static function download(string $filePath, int $maxBytes = 20 * 1024 * 1024): string
    {
        $token = Env::get('TELEGRAM_BOT_TOKEN');
        if (preg_match('#^[A-Za-z0-9_./-]+$#', $filePath) !== 1 || str_contains($filePath, '..')) {
            throw new \InvalidArgumentException('Invalid Telegram file path.');
        }
        $response = (new AmpTelegramTransport())->request('GET', "https://api.telegram.org/file/bot{$token}/{$filePath}", [], '', 30.0, $maxBytes);
        if ($response->status !== 200) {
            throw new \RuntimeException("Telegram file download answered {$response->status}.");
        }

        return $response->body;
    }
}
