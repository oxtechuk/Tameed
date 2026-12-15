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
 * Claude (Anthropic Messages API) over REST, the same way the Gemini adapter works.
 *
 * Every content block Claude returns is kept verbatim under the "anthropic" key of a
 * neutral part (thinking blocks must be sent back unchanged on the next request).
 * Text and tool_use blocks also carry the neutral "text" / "functionCall" keys, so the
 * runner, the transcript view and the other adapters can read them.
 */
class AnthropicProvider implements LlmProvider
{
    public const BASE_URL = 'https://api.anthropic.com/v1';

    public const API_VERSION = '2026-10-21';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function __construct(private readonly ?string $apiKey) {}

    public function name(): string
    {
        return 'anthropic';
    }

    public function generate(string $system, array $contents, array $tools, array $options = []): LlmResult
    {
        $model = (string) ($options['model'] ?? 'claude-opus-5-5');

        $body = [
            'model' => $model,
            'max_tokens' => (int) ($options['max_output_tokens'] ?? 8000),
            'system' => $system,
            'messages' => $this->messages($contents),
            // Caches the conversation prefix: the tool loop re-sends it every round.
            'cache_control' => ['type' => 'ephemeral'],
        ];

        if (! empty($options['effort']) && self::supportsEffort($model)) {
            $body['output_config'] = ['effort' => (string) $options['effort']];
        }

        if ($tools !== []) {
            $body['tools'] = array_map(fn (array $tool) => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'input_schema' => SchemaConverter::toJsonSchema($tool['parameters'] ?? null),
            ], $tools);
            if (($options['tool_mode'] ?? 'AUTO') === 'NONE') {
                $body['tool_choice'] = ['type' => 'none'];
            }
        }

        $headers = [];
        if (self::supportsFallbacks($model)) {
            // A safety decline is retried server-side on a model chosen by Anthropic.
            $body['fallbacks'] = 'default';
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
        }

        $response = $this->send(fn () => $this->client()->withHeaders($headers)->post('/messages', $body));

        $blocks = array_values((array) $response->json('content', []));
        $text = '';
        $functionCalls = [];
        $parts = [];

        foreach ($blocks as $block) {
            $part = ['anthropic' => $block];
            if (($block['type'] ?? null) === 'text') {
                $text .= (string) $block['text'];
                $part['text'] = (string) $block['text'];
            } elseif (($block['type'] ?? null) === 'tool_use') {
                $call = ['id' => (string) $block['id'], 'name' => (string) $block['name'], 'args' => (array) ($block['input'] ?? [])];
                $functionCalls[] = $call;
                $part['functionCall'] = $call;
            }
            $parts[] = $part;
        }

        $stopReason = $response->json('stop_reason');
        if ($stopReason === 'refusal' && trim($text) === '') {
            $text = 'أعتذر، لا أستطيع المساعدة في هذا الطلب. جرّب صياغة أخرى أو سؤالاً عن بيانات النظام.';
        }

        $usage = (array) $response->json('usage', []);

        return new LlmResult(
            text: trim($text),
            functionCalls: $stopReason === 'refusal' ? [] : $functionCalls,
            rawParts: $parts,
            tokensIn: (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0),
            tokensOut: (int) ($usage['output_tokens'] ?? 0),
            finishReason: is_string($stopReason) ? $stopReason : null,
        );
    }

    public function testConnection(?string $apiKey = null): array
    {
        $apiKey ??= $this->apiKey;
        if ($apiKey === null || $apiKey === '') {
            return ['ok' => false, 'message' => 'لم يتم إدخال مفتاح Claude API بعد.', 'models' => []];
        }

        try {
            $response = $this->client($apiKey)->get('/models', ['limit' => 100]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'message' => 'تعذّر الاتصال بـ Claude: '.$e->getMessage(), 'models' => []];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'message' => 'رفض Claude المفتاح: '.($response->json('error.message') ?? "HTTP {$response->status()}"), 'models' => []];
        }

        $models = collect((array) $response->json('data', []))->pluck('id')->filter()->map(fn ($id) => (string) $id)->values()->all();

        return ['ok' => true, 'message' => 'تم الاتصال بنجاح.', 'models' => $models];
    }

    /** output_config.effort exists on the current Claude families only. */
    public static function supportsEffort(string $model): bool
    {
        return (bool) preg_match('/^claude-(opus-(4-[5-9]|5)|sonnet-(4-6|5)|haiku-5|fable|mythos)/', $model);
    }

    /** Server-side refusal fallbacks are offered on these models. */
    public static function supportsFallbacks(string $model): bool
    {
        return (bool) preg_match('/^claude-(fable-5-[12]|opus-5(-5)?$|sonnet-5-5)/', $model);
    }

    /**
     * Neutral contents → Claude messages.
     *
     * @param  list<array{role: string, parts: list<array<string, mixed>>}>  $contents
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    private function messages(array $contents): array
    {
        $messages = [];
        foreach ($contents as $content) {
            $role = $content['role'] === 'model' ? 'assistant' : 'user';
            $blocks = [];

            foreach ($content['parts'] as $part) {
                if (isset($part['anthropic']) && is_array($part['anthropic'])) {
                    $blocks[] = $part['anthropic'];
                } elseif (isset($part['functionCall'])) {
                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => (string) ($part['functionCall']['id'] ?? 'toolu_'.substr(md5(json_encode($part['functionCall'])), 0, 16)),
                        'name' => (string) $part['functionCall']['name'],
                        'input' => (object) ($part['functionCall']['args'] ?? []),
                    ];
                } elseif (isset($part['functionResponse'])) {
                    $result = $part['functionResponse']['response']['result'] ?? $part['functionResponse']['response'] ?? [];
                    $blocks[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => (string) ($part['functionResponse']['id'] ?? ''),
                        'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ...(isset($result['error']) ? ['is_error' => true] : []),
                    ];
                } elseif (isset($part['text']) && trim((string) $part['text']) !== '') {
                    $blocks[] = ['type' => 'text', 'text' => (string) $part['text']];
                }
            }

            if ($blocks !== []) {
                $messages[] = ['role' => $role, 'content' => $blocks];
            }
        }

        return $messages;
    }

    /**
     * Retries overload/rate-limit answers twice with a short backoff.
     *
     * @param  callable(): Response  $request
     */
    private function send(callable $request): Response
    {
        $lastError = null;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = $request();
            } catch (ConnectionException $e) {
                $lastError = new AssistantException('Claude connection failed: '.$e->getMessage(), 0, $e);
                usleep(700000 * $attempt);

                continue;
            }

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $lastError = new AssistantException("Claude HTTP {$status}: ".($response->json('error.message') ?? $response->body()));

            if (! in_array($status, [429, 500, 503, 529], true)) {
                throw $lastError;
            }

            Log::warning("Claude request failed with HTTP {$status} (attempt {$attempt}), retrying.");
            usleep(1000000 * $attempt);
        }

        throw $lastError ?? new AssistantException('Claude request failed.');
    }

    private function client(?string $apiKey = null): PendingRequest
    {
        $apiKey ??= $this->apiKey;
        if ($apiKey === null || $apiKey === '') {
            throw new AssistantException('Claude API key is not configured.');
        }

        return Http::baseUrl(self::BASE_URL)
            ->acceptJson()
            ->asJson()
            ->withOptions(HttpDefaults::options())
            ->withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => self::API_VERSION])
            ->timeout(120);
    }
}
