<?php

declare(strict_types=1);

namespace App\Services\Modules\Marketplace;

use RuntimeException;

/**
 * A marketplace call or a module installation failed; the message is safe to show to the admin.
 */
class MarketplaceException extends RuntimeException {}
