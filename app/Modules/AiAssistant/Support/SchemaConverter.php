<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Support;

/**
 * Tools are declared once in Gemini's OpenAPI subset (uppercase types: OBJECT, STRING...).
 * Claude and OpenAI take standard JSON Schema, so their adapters convert with this.
 */
final class SchemaConverter
{
    /**
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    public static function toJsonSchema(?array $schema): array
    {
        if ($schema === null || $schema === []) {
            return ['type' => 'object', 'properties' => new \stdClass];
        }

        $converted = self::convert($schema);
        if (($converted['type'] ?? null) === 'object' && empty($converted['properties'])) {
            $converted['properties'] = new \stdClass;
        }

        return $converted;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private static function convert(array $node): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            $out[$key] = match (true) {
                $key === 'type' && is_string($value) => strtolower($value),
                $key === 'properties' && is_array($value) => array_map(fn ($child) => is_array($child) ? self::convert($child) : $child, $value),
                $key === 'items' && is_array($value) => self::convert($value),
                default => $value,
            };
        }

        return $out;
    }
}
