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

namespace Onyx\Rss\Handler;

/**
 * Contract for format-specific SAX event handlers.
 *
 * @internal
 */
interface HandlerInterface
{
    /**
     * @param array<string, string> $attrs
     */
    public function tagOpen(string $tag, array $attrs): void;

    public function tagClose(string $tag): void;

    public function cdata(string $data): void;

    /**
     * The assembled document: channel/feed metadata under 'channel', a list
     * of items under 'items', plus 'image', 'textinput' and 'namespaces'
     * when the feed provides them.
     *
     * @return array<string, mixed>
     */
    public function result(): array;
}
