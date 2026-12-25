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
 * Handles RSS 1.0 (RDF) documents. Items are ordered by the channel's
 * items/rdf:li list when present, falling back to document order. Item ids
 * come from the rdf:about attribute.
 *
 * @internal
 */
final class RdfHandler extends AbstractHandler
{
    private const CONTAINERS = ['rdf:rdf', 'channel', 'item', 'image', 'textinput'];

    protected function isContainer(string $lowerTag): bool
    {
        return in_array($lowerTag, self::CONTAINERS, true);
    }

    protected function enterContainer(string $lowerTag, array $attrs): void
    {
        if ($lowerTag === 'rdf:rdf') {
            return;
        }

        if ($lowerTag === 'channel') {
            $this->scope = 'meta';

            return;
        }

        if ($lowerTag === 'item') {
            if ($this->scope === 'meta' || $this->scope === '') {
                $this->data['items'][] = ['id' => (string) ($attrs['rdf:about'] ?? '')];
                $this->itemIndex = count($this->data['items']) - 1;
                $this->scope = 'item';
            }

            return;
        }

        if ($this->scope === 'meta' || $this->scope === '') {
            $this->scope = $lowerTag;
        }
    }

    protected function leaveContainer(string $lowerTag): void
    {
        if ($lowerTag === 'rdf:rdf') {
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
        $this->data['items'] = $this->orderItems($this->data['items']);

        foreach ($this->data['items'] as &$item) {
            $this->normalizeItem($item);

            if (($item['id'] ?? '') === '') {
                $item['id'] = $this->textOf($item['link'] ?? null) ?? '';
            }
        }

        unset($item);

        $this->attachNamespaces();

        return $this->data;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function orderItems(array $items): array
    {
        $list = $this->data['channel']['rdf:li'] ?? null;

        if ($list === null) {
            return $items;
        }

        $byId = [];
        $remaining = [];

        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');

            if ($id !== '' && !isset($byId[$id])) {
                $byId[$id] = $item;
            } else {
                $remaining[] = $item;
            }
        }

        $ordered = [];

        foreach ($this->asList($list) as $entry) {
            $attrs = is_array($entry) ? ($entry['@attributes'] ?? []) : [];
            $about = (string) ($attrs['rdf:about'] ?? '');

            if (isset($byId[$about])) {
                $ordered[] = $byId[$about];
                unset($byId[$about]);
            }
        }

        return array_merge($ordered, array_values($byId), $remaining);
    }
}
