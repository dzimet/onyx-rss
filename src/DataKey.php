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

namespace Onyx\Rss;

/**
 * Which section of the parsed feed Parser::getData() should return.
 */
enum DataKey: string
{
    /** Channel (RSS/RDF) or feed (Atom) metadata. */
    case Meta = 'meta';

    /** Items/entries as a list. */
    case Items = 'items';

    /** Channel image, if present. */
    case Image = 'image';

    /** Channel textinput (RSS 0.9x/1.0 only), if present. */
    case TextInput = 'textinput';

    /** XML namespace declarations found while parsing. */
    case Namespaces = 'namespaces';
}
