<?php

declare(strict_types=1);

namespace Automations;

use Automations\Support\Camera;
use Automations\Support\HomeAgent;
use Automations\Support\HomeTools;
use Automations\Support\Telegram;
use Automations\Support\Transcriber;
use Pam\Telegram\Api;
use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\InputFile;
use Pam\Telegram\Keyboard\InlineKeyboard;
use Psr\Log\LoggerInterface;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\Disposable;
use Stewart\Contracts\HaContext;

/**
 * The house on Telegram, inside the Stewart daemon: /home panel, /status, /camera, the alert buttons, and plain
 * text or voice notes understood by Claude. Only TELEGRAM_CHAT_ID may use it.
 */
#[Automation(id: 'telegram-bot')]
final class TelegramBot implements App, Disposable
{
    private bool $running = false;

    public function __construct(
        private readonly HaContext $ha,
        private readonly LoggerInterface $logger,
        private readonly HomeTools $tools,
        private readonly HomeAgent $agent,
        private readonly Transcriber $transcriber,
        private readonly Camera $camera,
        private readonly string $cameraEntity = 'image.front_door_camera',
    ) {}

    public function initialize(): void
    {
        $api = Telegram::api();
        $owner = Telegram::chatId();
        if ($api === null || $owner === null) {
            $this->logger->notice('Set TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID in .env to enable the bot');

            return;
        }
        $bot = $this->build(new Bot($api, sessions: false), $owner);
        $this->running = true;
        \Amp\async($this->poll(...), $api, $bot)->ignore();
        $this->logger->info('Telegram bot polling');
    }

    public function dispose(): void
    {
        $this->running = false;
    }

    private function build(Bot $bot, int $owner): Bot
    {
        $bot->use(static function (Context $ctx, \Closure $next) use ($owner): mixed {
            if ($ctx->chatId() !== $owner) {
                $ctx->callbackData() !== null && $ctx->answer('Not allowed.');

                return null;
            }

            return $next();
        });

        $bot->command('start', fn (Context $ctx) => $ctx->reply(implode("\n", [
            'Hi! I run your house on PAM.',
            '/home — switch lights, locks and plugs',
            '/status — what is on, open or unlocked',
            '/camera — a photo from the camera',
            $this->agent->isEnabled() ? 'Or just tell me what you want, by text' . ($this->transcriber->isEnabled() ? ' or voice note.' : '.') : '',
        ])));
        $bot->command('home', fn (Context $ctx) => $ctx->reply(...$this->panel()));
        $bot->command('status', fn (Context $ctx) => $ctx->reply($this->status()));
        $bot->command('camera', fn (Context $ctx) => $this->sendCamera($ctx));

        $bot->callbackQuery('home', function (Context $ctx): void {
            $ctx->answer();
            $ctx->edit(...$this->panel());
        });
        $bot->callbackQuery('status', function (Context $ctx): void {
            $ctx->answer();
            $ctx->reply($this->status());
        });
        $bot->callbackQuery('camera', function (Context $ctx): void {
            $ctx->answer();
            $this->sendCamera($ctx);
        });
        $bot->callbackQuery('dismiss', static function (Context $ctx): void {
            $ctx->answer('OK');
            $ctx->editMarkup(null);
        });
        $bot->callbackQuery('/^(toggle!?|on!?|off|lock|unlock!?|open!?|close):([a-z_]+\.[a-z0-9_]+)$/', function (Context $ctx): void {
            if (!is_array($ctx->match)) {
                return;
            }
            $result = $this->tools->runButton($ctx->match[1], $ctx->match[2]);
            if ($result['confirm'] !== []) {
                // A panel tap on a lock or a gate: ask once more, with the same button the assistant shows.
                $ctx->answer('Confirm below');
                $ctx->reply($result['text'], ['reply_markup' => $this->confirmKeyboard($result['confirm'])]);

                return;
            }
            $ctx->answer(mb_substr($result['text'], 0, 190));
            $message = $ctx->callbackQuery()['message'] ?? [];
            $isPanel = is_array($message) && str_starts_with((string) ($message['text'] ?? ''), '🏠');
            \Amp\delay(0.6); // let Home Assistant report the new state
            $isPanel ? $ctx->edit(...$this->panel()) : $ctx->editMarkup(null);
        });

        $bot->on('message:voice', function (Context $ctx): void {
            $voice = $ctx->message()['voice'] ?? null;
            if (!$this->transcriber->isEnabled() || !is_array($voice) || !is_string($voice['file_id'] ?? null)) {
                $ctx->reply('Voice notes need WHISPER_URL (see compose.yaml, profile "voice").');

                return;
            }
            $ctx->api->call('sendChatAction', ['chat_id' => $ctx->chatId(), 'action' => 'typing']);
            $file = $ctx->api->call('getFile', ['file_id' => $voice['file_id']]);
            $path = is_array($file) && is_string($file['file_path'] ?? null) ? $file['file_path'] : '';
            $text = $this->transcriber->transcribe(Telegram::download($path), 'voice.ogg');
            $this->answerRequest($ctx, $text, "🎙 “{$text}”\n");
        });
        $bot->on('message:text', function (Context $ctx): void {
            $text = (string) ($ctx->message()['text'] ?? '');
            if (!str_starts_with($text, '/')) {
                $this->answerRequest($ctx, $text);
            }
        });

        $bot->catch(function (\Throwable $error, Context $ctx): void {
            $this->logger->warning('Bot handler failed', ['error' => $error->getMessage()]);
            $ctx->callbackData() !== null ? $ctx->answer('Something failed.') : $ctx->reply('Something failed: ' . $error->getMessage());
        });

        return $bot;
    }

    private function poll(Api $api, Bot $bot): void
    {
        $offset = 0;
        $failures = 0;
        $api->call('deleteWebhook');
        while ($this->running) {
            try {
                $updates = $api->call('getUpdates', ['offset' => $offset ?: null, 'timeout' => 25], 40.0);
                $failures = 0;
            } catch (\Throwable $error) {
                $this->logger->warning('Telegram polling failed', ['error' => $error->getMessage()]);
                \Amp\delay(min(30, 2 ** $failures++));
                continue;
            }
            foreach (is_array($updates) ? $updates : [] as $update) {
                if (!is_array($update) || !is_int($update['update_id'] ?? null)) {
                    continue;
                }
                $offset = max($offset, $update['update_id'] + 1);
                try {
                    /** @var array<string, mixed> $update */
                    $bot->handle($update);
                } catch (\Throwable $error) {
                    $this->logger->warning('Telegram update failed', ['error' => $error->getMessage()]);
                }
            }
        }
    }

    private function answerRequest(Context $ctx, string $text, string $prefix = ''): void
    {
        if (!$this->agent->isEnabled()) {
            $ctx->reply($prefix . 'Set ANTHROPIC_API_KEY to talk to the house. Meanwhile: /home');

            return;
        }
        $ctx->api->call('sendChatAction', ['chat_id' => $ctx->chatId(), 'action' => 'typing']);
        $reply = $this->agent->ask($text);
        $extra = $reply['confirm'] === [] ? [] : ['reply_markup' => $this->confirmKeyboard($reply['confirm'])];
        $ctx->reply($prefix . $reply['text'], $extra);
    }

    /** @param array<string, string> $confirm label => callback data */
    private function confirmKeyboard(array $confirm): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();
        foreach ($confirm as $label => $action) {
            $keyboard->text($label, $action)->row();
        }

        return $keyboard->text('✖️ Cancel', 'dismiss');
    }

    private function sendCamera(Context $ctx): void
    {
        $photo = $this->camera->snapshot($this->cameraEntity);
        $photo === null
            ? $ctx->reply('The camera is not available.')
            : $ctx->replyWithPhoto(InputFile::fromContents($photo, 'camera.jpg'), ['caption' => '📷 ' . date('H:i')]);
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function panel(): array
    {
        $keyboard = InlineKeyboard::make();
        foreach ($this->ha->listStates() as $entity) {
            $id = $entity->entityId->value;
            $name = is_string($entity->attributes['friendly_name'] ?? null) ? $entity->attributes['friendly_name'] : $id;
            [$label, $action] = match ($entity->getDomain()) {
                'light' => [($entity->state === 'on' ? '💡 ' : '⚫ ') . $name, "toggle:{$id}"],
                'switch' => [($entity->state === 'on' ? '🟢 ' : '⚪ ') . $name, "toggle:{$id}"],
                'lock' => $entity->state === 'locked' ? ["🔒 {$name}", "unlock:{$id}"] : ["🔓 {$name}", "lock:{$id}"],
                default => [null, null],
            };
            if ($label !== null && $action !== null) {
                $keyboard->text($label, $action)->row();
            }
        }
        $keyboard->text('📷 Camera', 'camera')->text('📋 Status', 'status')->text('🔄', 'home');

        return ['🏠 PAM Home — tap to switch:', ['reply_markup' => $keyboard]];
    }

    private function status(): string
    {
        $names = fn (string $selector, string $state, string $contains = ''): array => array_values(array_map(
            static fn ($e): string => is_string($e->attributes['friendly_name'] ?? null) ? $e->attributes['friendly_name'] : $e->entityId->value,
            array_filter(
                iterator_to_array($this->ha->listStates($selector), false),
                static fn ($e): bool => $e->state === $state && ($contains === '' || str_contains($e->entityId->value, $contains)),
            ),
        ));
        $value = fn (string $id): string => $this->ha->getState($id)->state ?? '?';
        $list = static fn (array $items): string => \count($items) . ($items === [] ? '' : ': ' . implode(', ', $items));

        return implode("\n", [
            '📋 House status',
            "🌡 Outside: {$value('sensor.outside_temperature')} °C, {$value('sensor.outside_humidity')}% humidity",
            "⚡ Power: {$value('sensor.power_consumption')} W",
            '💡 Lights on ' . $list($names('light.*', 'on')),
            '🔓 Unlocked ' . $list($names('lock.*', 'unlocked')),
            '🪟 Open windows ' . $list($names('cover.*', 'open', 'window')),
            "🚨 Alarm: {$value('alarm_control_panel.security')}",
        ]);
    }
}
