<?php

declare(strict_types=1);

namespace Tests;

use Attribute;

/**
 * Skips a test (class or method) when the module folder app/Modules/<directory> is missing,
 * e.g. on a client project where that marketplace module was not downloaded.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresModule
{
    public function __construct(public readonly string $directory) {}
}
