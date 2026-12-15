<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Services;

use App\Modules\AiAssistant\Contracts\LlmProvider;
use App\Modules\AiAssistant\Tools\AssistantTool;
use App\Modules\AiAssistant\Tools\ToolContext;
use Closure;

/**
 * Everything that differs between the customer assistant (Gemini, store tools)
 * and the internal assistant سالم (Claude/GPT, data tools) for one turn.
 */
final class AssistantProfile
{
    /**
     * @param  list<array<string, mixed>>  $declarations
     * @param  Closure(string): ?AssistantTool  $findTool
     * @param  array<string, mixed>  $options  passed to the provider (model, temperature, effort, max_output_tokens)
     * @param  list<string>  $blockedKeywords
     */
    public function __construct(
        public readonly LlmProvider $provider,
        public readonly string $system,
        public readonly array $declarations,
        public readonly Closure $findTool,
        public readonly ToolContext $context,
        public readonly array $options,
        public readonly int $maxRounds,
        public readonly int $historyWindow,
        public readonly string $emptyReply,
        public readonly string $unavailableReply,
        public readonly string $disclaimer = '',
        public readonly array $blockedKeywords = [],
        public readonly string $blockedReply = '',
    ) {}
}
