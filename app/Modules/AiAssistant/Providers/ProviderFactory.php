<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Providers;

use App\Modules\AiAssistant\Contracts\LlmProvider;
use App\Modules\AiAssistant\Support\AssistantException;

/**
 * Builds the internal assistant's provider: Claude or GPT with the showroom's own key,
 * or Gemini with the same key as the customer assistant (GeminiProvider reads it from the settings).
 */
class ProviderFactory
{
    public function make(string $provider, ?string $apiKey): LlmProvider
    {
        return match ($provider) {
            'anthropic' => new AnthropicProvider($apiKey),
            'openai' => new OpenAiProvider($apiKey),
            'gemini' => app(GeminiProvider::class),
            default => throw new AssistantException("Unknown assistant provider: {$provider}"),
        };
    }
}
