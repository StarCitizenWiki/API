<?php

declare(strict_types=1);

namespace App\Attributes;

use Attribute;

/**
 * Allows shared caching of redirects from a controller with cache tags. Only for controllers whose
 * redirects depend on nothing but the URL and the tagged data.
 */
#[Attribute(Attribute::TARGET_CLASS)]
class CacheRedirects {}
