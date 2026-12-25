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
 * The feed format detected while parsing. The exact version (if any) is
 * available separately via Parser::$formatVersion.
 */
enum FeedFormat: string
{
    /** RSS 0.90 - 0.94 and 2.0 (the <rss> family). */
    case Rss = 'rss';

    /** RSS 1.0 (the RDF <rdf:RDF> family). */
    case Rdf = 'rdf';

    /** Atom 0.3 and 1.0 (the <feed> family). */
    case Atom = 'atom';
}
