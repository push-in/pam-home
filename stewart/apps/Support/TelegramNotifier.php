<?php

declare(strict_types=1);

namespace Automations\Support;

use Pam\Telegram\InputFile;
use Pam\Telegram\Keyboard\InlineKeyboard;
use Psr\Log\LoggerInterface;
use Stewart\Contracts\HaContext;

/**
 * Sends alerts to the owner's Telegram (pushinbr/pam-telegram) and fires a pam_home_alert event in Home Assistant,
 * which the dashboard shows. Without TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID the alert is only logged and shown.
 */
final readonly class TelegramNotifier implements Notifier
{
    public function __construct(private LoggerInterface $logger, private HaContext $ha)
    {
    }

    public function send(string $text, array $buttons = [], ?string $photo = null): void
    {
        try {
            $this->ha->fireEvent('pam_home_alert', ['text' => $text]);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not fire the dashboard event', ['error' => $error->getMessage()]);
        }

        $api = Telegram::api();
        if ($api === null) {
            $this->logger->notice('Telegram is not configured; alert only logged', ['text' => $text]);

            return;
        }
        $params = ['chat_id' => Telegram::chatId()];
        if ($buttons !== []) {
            $keyboard = InlineKeyboard::make();
            foreach ($buttons as $label => $action) {
                $keyboard->text($label, $action);
            }
            $params['reply_markup'] = $keyboard;
        }
        try {
            $photo === null
                ? $api->call('sendMessage', $params + ['text' => $text])
                : $api->call('sendPhoto', $params + ['caption' => $text, 'photo' => InputFile::fromContents($photo, 'camera.jpg')]);
        } catch (\Throwable $error) {
            $this->logger->warning('Telegram alert failed', ['error' => $error->getMessage()]);
        }
    }
}
