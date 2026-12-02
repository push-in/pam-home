<?php

declare(strict_types=1);

namespace Automations\Support;

use Amp\Http\Client\BufferedContent;
use Amp\Http\Client\Form;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;

/** Speech to text with Whisper on the GPU (openai-whisper-asr-webservice, see compose.yaml); WHISPER_URL enables it. */
final readonly class Transcriber
{
    public function isEnabled(): bool
    {
        return Env::get('WHISPER_URL') !== '';
    }

    public function transcribe(string $audio, string $fileName = 'voice.ogg'): string
    {
        $form = new Form();
        $form->addStream('audio_file', BufferedContent::fromString($audio, 'application/octet-stream'), $fileName);
        $request = new Request(rtrim(Env::get('WHISPER_URL'), '/') . '/asr?task=transcribe&output=json&encode=true', 'POST', $form);
        $request->setTransferTimeout(120);
        $request->setInactivityTimeout(120);
        $response = HttpClientBuilder::buildDefault()->request($request);
        $body = $response->getBody()->buffer();
        $data = json_decode($body, true);
        if ($response->getStatus() !== 200 || !is_array($data) || !is_string($data['text'] ?? null)) {
            throw new \RuntimeException("Whisper answered {$response->getStatus()}.");
        }

        return trim($data['text']);
    }
}
