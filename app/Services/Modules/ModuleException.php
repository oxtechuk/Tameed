<?php

declare(strict_types=1);

namespace App\Services\Modules;

use RuntimeException;

/**
 * A module operation that cannot be done (missing dependency, module still required...).
 * The message is user-facing (Arabic).
 */
class ModuleException extends RuntimeException {}
