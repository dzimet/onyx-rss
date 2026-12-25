<?php

declare(strict_types=1);

/*
 * This file is part of the onyx-rss package.
 *
 * Copyright (c) 2003 Edward R. Swindelles
 * Copyright (c) 2026 dzimet
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Onyx\Rss\Exception;

use RuntimeException;

/**
 * Thrown when a cache file cannot be read, written, or is corrupted.
 */
final class CacheException extends RuntimeException implements ExceptionInterface
{
}
