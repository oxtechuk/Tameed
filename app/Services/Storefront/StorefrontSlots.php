<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use Closure;
use Throwable;

/**
 * HTML that modules add to the storefront shell (resources/views/app.blade.php),
 * whatever frontend renders the store (bundled SPA or a project storefront).
 *
 * Slots: "head" (before analytics / pixels, so a module can set consent defaults),
 * "body" (end of <body>).
 *
 * A module registers from its provider:
 *   $this->callAfterResolving(StorefrontSlots::class, fn (StorefrontSlots $slots) => $slots->push('head', fn () => view(...)->render()));
 */
class StorefrontSlots
{
    public const HEAD = 'head';

    public const BODY = 'body';

    /** @var array<string, list<Closure|string>> */
    private array $snippets = [];

    public function push(string $slot, Closure|string $html): void
    {
        $this->snippets[$slot][] = $html;
    }

    public function has(string $slot): bool
    {
        return ($this->snippets[$slot] ?? []) !== [];
    }

    /**
     * A failing module snippet is logged and skipped: it must never break the storefront.
     */
    public function render(string $slot): string
    {
        $html = '';

        foreach ($this->snippets[$slot] ?? [] as $snippet) {
            try {
                $html .= ($snippet instanceof Closure ? (string) $snippet() : $snippet)."\n";
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $html;
    }
}
