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
 * Thrown when the document is well-formed XML but its root element does not
 * belong to any recognized feed format (RSS, RSS 1.0/RDF or Atom).
 */
final class UnsupportedFormatException extends RuntimeException implements ExceptionInterface
{
}
