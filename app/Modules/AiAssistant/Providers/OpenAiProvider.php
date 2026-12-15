<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Providers;

use App\Modules\AiAssistant\Contracts\LlmProvider;
use App\Modules\AiAssistant\Support\AssistantException;
use App\Modules\AiAssistant\Support\HttpDefaults;
use App\Modules\AiAssistant\Support\LlmResult;
use App\Modules\AiAssistant\Support\SchemaConverter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI (Chat Completions with function calling) over REST.
 * Model turns are stored as neutral "text" / "functionCall" parts.
 */
class OpenAiProvider implements LlmProvider
{
    public const BASE_URL = 'https://api.openai.com/v1';

    public function __construct(private readonly ?string $apiKey) {}

    public function name(): string
    {
        return 'openai';
    }

    public function generate(string $system, array $contents, array $tools, array $options = []): LlmResult
    {
        $model = (string) ($options['model'] ?? 'gpt-5');

        $body = [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $system], ...$this->messages($contents)],
            'max_completion_tokens' => (int) ($options['max_output_tokens'] ?? 8000),
        ];

        if (! empty($options['effort']) && self::isReasoningModel($model)) {
            $body['reasoning_effort'] = (string) $options['effort'];
        }

        if ($tools !== []) {
            $body['tools'] = array_map(fn (array $tool) => [
                'type' => 'function',
                'function' => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                    'parameters' => SchemaConverter::toJsonSchema($tool['parameters'] ?? null),
                ],
            ], $tools);
            $body['tool_choice'] = ($options['tool_mode'] ?? 'AUTO') === 'NONE' ? 'none' : 'auto';
        }

        $response = $this->send(fn () => $this->client()->post('/chat/completions', $body));

        $message = (array) $response->json('choices.0.message', []);
        $text = trim((string) ($message['content'] ?? ''));
        if ($text === '' && ! empty($message['refusal'])) {
            $text = (string) $message['refusal'];
        }

        $functionCalls = [];
        $parts = $text !== '' ? [['text' => $text]] : [];
        foreach ((array) ($message['tool_calls'] ?? []) as $toolCall) {
            if (($toolCall['type'] ?? 'function') !== 'function') {
                continue;
            }
            $args = json_decode((string) ($toolCall['function']['arguments'] ?? '{}'), true);
            $call = ['id' => (string) $toolCall['id'], 'name' => (string) $toolCall['function']['name'], 'args' => is_array($args) ? $args : []];
            $functionCalls[] = $call;
            $parts[] = ['functionCall' => $call];
        }

        return new LlmResult(
            text: $text,
            functionCalls: $functionCalls,
            rawParts: $parts,
            tokensIn: (int) $response->json('usage.prompt_tokens', 0),
            tokensOut: (int) $response->json('usage.completion_tokens', 0),
            finishReason: $response->json('choices.0.finish_reason'),
        );
    }

    public function testConnection(?string $apiKey = null): array
    {
        $apiKey ??= $this->apiKey;
        if ($apiKey === null || $apiKey === '') {
            return ['ok' => false, 'message' => 'لم يتم إدخال مفتاح OpenAI API بعد.', 'models' => []];
        }

        try {
            $response = $this->client($apiKey)->get('/models');
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => 'تعذّر الاتصال بـ OpenAI: '.$e->getMessage(), 'models' => []];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'message' => 'رفض OpenAI المفتاح: '.($response->json('error.message') ?? "HTTP {$response->status()}"), 'models' => []];
        }

        $models = collect((array) $response->json('data', []))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->filter(fn (string $id) => preg_match('/^(gpt-|o\d)/', $id) && ! preg_match('/(audio|realtime|transcribe|tts|image|search)/', $id))
            ->sort()
            ->values()
            ->all();

        return ['ok' => true, 'message' => 'تم الاتصال بنجاح.', 'models' => $models];
    }

    public static function isReasoningModel(string $model): bool
    {
        return (bool) preg_match('/^(gpt-5|o\d)/', $model);
    }

    /**
     * Neutral contents → Chat Completions messages (function results become "tool" messages).
     *
     * @param  list<array{role: string, parts: list<array<string, mixed>>}>  $contents
     * @return list<array<string, mixed>>
     */
    private function messages(array $contents): array
    {
        $messages = [];
        foreach ($contents as $content) {
            if ($content['role'] === 'model') {
                $text = '';
                $toolCalls = [];
                foreach ($content['parts'] as $part) {
                    if (isset($part['functionCall'])) {
                        $toolCalls[] = [
                            'id' => (string) ($part['functionCall']['id'] ?? 'call_'.substr(md5(json_encode($part['functionCall'])), 0, 16)),
                            'type' => 'function',
                            'function' => [
                                'name' => (string) $part['functionCall']['name'],
                                'arguments' => json_encode((object) ($part['functionCall']['args'] ?? []), JSON_UNESCAPED_UNICODE),
                            ],
                        ];
                    } elseif (isset($part['text'])) {
                        $text .= (string) $part['text'];
                    }
                }
                if ($text === '' && $toolCalls === []) {
                    continue;
                }
                $messages[] = array_filter(['role' => 'assistant', 'content' => $text !== '' ? $text : null, 'tool_calls' => $toolCalls ?: null], fn ($v) => $v !== null);

                continue;
            }

            $text = '';
            foreach ($content['parts'] as $part) {
                if (isset($part['functionResponse'])) {
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($part['functionResponse']['id'] ?? ''),
                        'content' => json_encode($part['functionResponse']['response']['result'] ?? $part['functionResponse']['response'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                } elseif (isset($part['text'])) {
                    $text .= (string) $part['text'];
                }
            }
            if ($text !== '') {
                $messages[] = ['role' => 'user', 'content' => $text];
            }
        }

        return $messages;
    }

    /**
     * @param  callable(): Response  $request
     */
    private function send(callable $request): Response
    {
        $lastError = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = $request();
            } catch (ConnectionException $e) {
                $lastError = new AssistantException('OpenAI connection failed: '.$e->getMessage(), 0, $e);
                usleep(700000 * $attempt);

                continue;
            }

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $lastError = new AssistantException("OpenAI HTTP {$status}: ".($response->json('error.message') ?? $response->body()));

            if (! in_array($status, [429, 500, 502, 503], true)) {
                throw $lastError;
            }

            Log::warning("OpenAI request failed with HTTP {$status} (attempt {$attempt}), retrying.");
            usleep(1000000 * $attempt);
        }

        throw $lastError ?? new AssistantException('OpenAI request failed.');
    }

    private function client(?string $apiKey = null): PendingRequest
    {
        $apiKey ??= $this->apiKey;
        if ($apiKey === null || $apiKey === '') {
            throw new AssistantException('OpenAI API key is not configured.');
        }

        return Http::baseUrl(self::BASE_URL)
            ->acceptJson()
            ->asJson()
            ->withOptions(HttpDefaults::options())
            ->withToken($apiKey)
            ->timeout(120);
    }
}
