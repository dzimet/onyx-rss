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
 * Handles RSS 0.90 - 0.94 and 2.0 documents (the <rss> family).
 *
 * @internal
 */
final class RssHandler extends AbstractHandler
{
    private const CONTAINERS = ['rss', 'channel', 'item', 'image', 'textinput'];

    protected function isContainer(string $lowerTag): bool
    {
        return in_array($lowerTag, self::CONTAINERS, true);
    }

    protected function enterContainer(string $lowerTag, array $attrs): void
    {
        if ($lowerTag === 'rss' || $lowerTag === 'channel') {
            if ($lowerTag === 'channel') {
                $this->scope = 'meta';
            }

            return;
        }

        if ($this->scope === 'meta' || $this->scope === '') {
            if ($lowerTag === 'item') {
                $this->data['items'][] = [];
                $this->itemIndex = count($this->data['items']) - 1;
                $this->scope = 'item';
            } else {
                $this->scope = $lowerTag;
            }
        }
    }

    protected function leaveContainer(string $lowerTag): void
    {
        if ($lowerTag === 'rss') {
            return;
        }

        if ($lowerTag === 'channel') {
            if ($this->scope === 'meta') {
                $this->scope = '';
            }

            return;
        }

        if ($lowerTag === 'item' && $this->scope === 'item') {
            $this->scope = 'meta';

            return;
        }

        if (in_array($lowerTag, ['image', 'textinput'], true) && $this->scope === $lowerTag) {
            $this->scope = 'meta';
        }
    }

    public function result(): array
    {
        foreach ($this->data['items'] as &$item) {
            $this->normalizeItem($item);
        }

        unset($item);

        $this->attachNamespaces();

        return $this->data;
    }
}
