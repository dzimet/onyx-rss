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

use OutOfBoundsException;

/**
 * Thrown when an item is requested at an index that does not exist.
 */
final class InvalidItemException extends OutOfBoundsException implements ExceptionInterface
{
}
