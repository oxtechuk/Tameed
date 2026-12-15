<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Providers;

use App\Modules\AiAssistant\Contracts\LlmProvider;
use App\Modules\AiAssistant\Support\AssistantException;

/**
 * Builds the internal assistant's provider (Claude or GPT) with the showroom's own key.
 * The customer assistant keeps Gemini (bound to LlmProvider) for its lower token cost.
 */
class ProviderFactory
{
    public function make(string $provider, ?string $apiKey): LlmProvider
    {
        return match ($provider) {
            'anthropic' => new AnthropicProvider($apiKey),
            'openai' => new OpenAiProvider($apiKey),
            default => throw new AssistantException("Unknown assistant provider: {$provider}"),
        };
    }
}
