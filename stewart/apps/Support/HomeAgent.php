<?php

declare(strict_types=1);

namespace Automations\Support;

use Anthropic\Beta\Messages\BetaAssistantMessageParam;
use Anthropic\Beta\Messages\BetaFallbackBlock;
use Anthropic\Beta\Messages\BetaFallbackBlockParam;
use Anthropic\Beta\Messages\BetaRedactedThinkingBlock;
use Anthropic\Beta\Messages\BetaRedactedThinkingBlockParam;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaTextBlockParam;
use Anthropic\Beta\Messages\BetaThinkingBlock;
use Anthropic\Beta\Messages\BetaThinkingBlockParam;
use Anthropic\Beta\Messages\BetaToolResultBlockParam;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Beta\Messages\BetaToolUseBlockParam;
use Anthropic\Beta\Messages\BetaUserMessageParam;
use Anthropic\Client;
use Anthropic\RequestOptions;
use Psr\Log\LoggerInterface;

/**
 * "Turn off everything in the living room and lock the door": Claude reads the request, looks at the devices and
 * calls HomeTools. Needs ANTHROPIC_API_KEY. The HTTP calls go through amphp, so the worker keeps running meanwhile.
 */
final class HomeAgent
{
    private const string MODEL = 'claude-opus-5-5';

    private const string SYSTEM = <<<'TXT'
        You are the assistant of a smart home, talking to its owner on Telegram. Use the tools to look at the devices and
        act on them. Do what the owner asks, nothing more; when a request is ambiguous, pick the obvious device or ask one
        short question. Reply in the owner's language in one or two short sentences, saying what you did. If an action
        needs confirmation, say that a button is waiting for them. Never claim something was done when a tool said it was not.
        TXT;

    public function __construct(
        private readonly HomeTools $tools,
        private readonly LoggerInterface $logger,
        private ?Client $client = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->client !== null || Env::get('ANTHROPIC_API_KEY') !== '';
    }

    /** @return array{text: string, confirm: array<string, string>} */
    public function ask(string $request): array
    {
        $client = $this->client ??= $this->makeClient();
        $messages = [BetaUserMessageParam::with($request)];
        $confirm = [];

        for ($turn = 0; $turn < 8; ++$turn) {
            $response = $client->beta->messages->create(
                maxTokens: 4096,
                messages: $messages,
                model: self::MODEL,
                // Opt-in server-side fallback when the model declines for policy reasons.
                fallbacks: 'default',
                outputConfig: ['effort' => 'low'],
                system: self::SYSTEM,
                tools: $this->tools->definitions(),
                betas: ['server-side-fallback-2026-07-01'],
            );

            if ($response->stopReason === 'refusal') {
                return ['text' => 'Sorry, I cannot help with that.', 'confirm' => []];
            }
            if ($response->stopReason !== 'tool_use') {
                $text = '';
                foreach ($response->content as $block) {
                    if ($block instanceof BetaTextBlock) {
                        $text .= $block->text;
                    }
                }

                return ['text' => trim($text) !== '' ? trim($text) : 'Done.', 'confirm' => $confirm];
            }

            $results = [];
            foreach ($response->content as $block) {
                if ($block instanceof BetaToolUseBlock) {
                    $input = $block->input;
                    $this->logger->info('Assistant tool call', ['tool' => $block->name, 'input' => $input]);
                    try {
                        $outcome = $this->tools->execute($block->name, $input);
                        $confirm += $outcome['confirm'];
                        $results[] = BetaToolResultBlockParam::with(toolUseID: $block->id, content: $outcome['text']);
                    } catch (\Throwable $error) {
                        $results[] = BetaToolResultBlockParam::with(toolUseID: $block->id, content: 'Failed: ' . $error->getMessage(), isError: true);
                    }
                }
            }
            // The assistant turn goes back unchanged, thinking blocks included.
            $messages[] = BetaAssistantMessageParam::with(array_map(self::toParam(...), $response->content));
            $messages[] = BetaUserMessageParam::with($results);
        }

        return ['text' => 'That took too many steps; try a simpler request.', 'confirm' => $confirm];
    }

    private static function toParam(object $block): BetaTextBlockParam|BetaToolUseBlockParam|BetaThinkingBlockParam|BetaRedactedThinkingBlockParam|BetaFallbackBlockParam
    {
        return match (true) {
            $block instanceof BetaTextBlock => BetaTextBlockParam::fromArray($block->toProperties()),
            $block instanceof BetaToolUseBlock => BetaToolUseBlockParam::fromArray($block->toProperties()),
            $block instanceof BetaThinkingBlock => BetaThinkingBlockParam::fromArray($block->toProperties()),
            $block instanceof BetaRedactedThinkingBlock => BetaRedactedThinkingBlockParam::fromArray($block->toProperties()),
            $block instanceof BetaFallbackBlock => BetaFallbackBlockParam::fromArray($block->toProperties()),
            default => throw new \UnexpectedValueException('Unexpected content block ' . $block::class),
        };
    }

    private function makeClient(): Client
    {
        AmpHttpDiscovery::register();

        return new Client(apiKey: Env::get('ANTHROPIC_API_KEY'), requestOptions: RequestOptions::with(timeout: 120.0));
    }
}
