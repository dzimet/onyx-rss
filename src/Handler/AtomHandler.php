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
 * Handles Atom 1.0 (and 0.3, via its element aliases) documents.
 *
 * Feed-level data lands under 'channel' for a uniform cross-format shape;
 * normalized keys (link, description, author, date, id, categories) are
 * derived from Atom's richer structure while raw elements are preserved.
 *
 * @internal
 */
final class AtomHandler extends AbstractHandler
{
    private const CONTAINERS = ['feed', 'entry', 'author'];

    /**
     * @var array{name: string, email: string, uri: string}|null
     */
    private ?array $authorBuffer = null;

    protected function isContainer(string $lowerTag): bool
    {
        return in_array($lowerTag, self::CONTAINERS, true);
    }

    protected function enterContainer(string $lowerTag, array $attrs): void
    {
        if ($lowerTag === 'feed') {
            $this->scope = 'meta';

            return;
        }

        if ($lowerTag === 'entry') {
            if ($this->scope === 'meta' || $this->scope === '') {
                $this->data['items'][] = [];
                $this->itemIndex = count($this->data['items']) - 1;
                $this->scope = 'item';
            }

            return;
        }

        if ($lowerTag === 'author' && ($this->scope === 'meta' || $this->scope === 'item')) {
            $this->authorBuffer ??= ['name' => '', 'email' => '', 'uri' => ''];
        }
    }

    protected function leaveContainer(string $lowerTag): void
    {
        if ($lowerTag === 'feed') {
            if ($this->scope === 'meta') {
                $this->scope = '';
            }

            return;
        }

        if ($lowerTag === 'entry') {
            if ($this->scope === 'item') {
                $this->scope = 'meta';
            }

            return;
        }

        if ($lowerTag === 'author') {
            $this->flushAuthor();
        }
    }

    protected function commitLeaf(): void
    {
        if ($this->authorBuffer !== null && $this->inLeaf) {
            $key = strtolower($this->leafTag);

            if (array_key_exists($key, $this->authorBuffer)) {
                $this->authorBuffer[$key] .= $this->leafText;
            }

            $this->abandonLeaf();

            return;
        }

        parent::commitLeaf();
    }

    public function result(): array
    {
        $this->data['channel'] = $this->normalizeFeed($this->data['channel']);

        foreach ($this->data['items'] as &$item) {
            $item = $this->normalizeEntry($item);
        }

        unset($item);

        $this->attachNamespaces();

        return $this->data;
    }

    private function flushAuthor(): void
    {
        if ($this->authorBuffer === null) {
            return;
        }

        $author = array_filter($this->authorBuffer, static fn (string $value): bool => $value !== '');
        $this->authorBuffer = null;

        if ($author === []) {
            return;
        }

        $this->storeList('authors', $author);

        if (isset($author['name']) && !$this->scopeHas('author')) {
            $this->store('author', $author['name']);
        }
    }

    /**
     * @param array<string, mixed> $feed
     *
     * @return array<string, mixed>
     */
    private function normalizeFeed(array $feed): array
    {
        if (!isset($feed['updated']) && isset($feed['modified'])) {
            $feed['updated'] = $feed['modified'];
        }

        if (!isset($feed['description'])) {
            foreach (['subtitle', 'tagline'] as $key) {
                if (isset($feed[$key])) {
                    $feed['description'] = $this->textOf($feed[$key]) ?? '';
                    break;
                }
            }
        }

        if (!isset($feed['date']) && isset($feed['updated'])) {
            $feed['date'] = $this->textOf($feed['updated']) ?? '';
        }

        return $this->applyLinks($feed);
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $entry): array
    {
        if (!isset($entry['updated']) && isset($entry['modified'])) {
            $entry['updated'] = $entry['modified'];
        }

        if (!isset($entry['published'])) {
            foreach (['created', 'issued'] as $key) {
                if (isset($entry[$key])) {
                    $entry['published'] = $entry[$key];
                    break;
                }
            }
        }

        if (!isset($entry['description'])) {
            foreach (['content', 'summary'] as $key) {
                if (isset($entry[$key])) {
                    $text = $this->textOf($entry[$key]);

                    if ($text !== null) {
                        $entry['description'] = $text;
                        break;
                    }
                }
            }
        }

        if (!isset($entry['date'])) {
            foreach (['published', 'updated'] as $key) {
                if (isset($entry[$key])) {
                    $text = $this->textOf($entry[$key]);

                    if ($text !== null) {
                        $entry['date'] = $text;
                        break;
                    }
                }
            }
        }

        if (isset($entry['id'])) {
            $entry['id'] = $this->textOf($entry['id']) ?? '';
        }

        if (isset($entry['category']) && !isset($entry['categories'])) {
            $terms = [];

            foreach ($this->asList($entry['category']) as $category) {
                $attrs = is_array($category) ? ($category['@attributes'] ?? []) : [];

                if (isset($attrs['term'])) {
                    $terms[] = (string) $attrs['term'];
                } else {
                    $text = $this->textOf($category);

                    if ($text !== null) {
                        $terms[] = $text;
                    }
                }
            }

            $entry['categories'] = $terms;
        }

        return $this->applyLinks($entry);
    }

    /**
     * Replaces raw <link> elements with a normalized 'link' (href of the
     * alternate link, falling back to self) while preserving all link
     * entries under 'links'.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function applyLinks(array $row): array
    {
        if (!array_key_exists('link', $row)) {
            return $row;
        }

        $links = $this->asList($row['link']);
        $alternate = null;
        $self = null;

        foreach ($links as $link) {
            $attrs = is_array($link) ? ($link['@attributes'] ?? []) : [];

            if (!isset($attrs['href'])) {
                continue;
            }

            $rel = strtolower((string) ($attrs['rel'] ?? 'alternate'));

            if ($rel === 'alternate' && $alternate === null) {
                $alternate = (string) $attrs['href'];
            }

            if ($rel === 'self' && $self === null) {
                $self = (string) $attrs['href'];
            }
        }

        $row['links'] = $links;

        $href = $alternate ?? $self;

        if ($href === null) {
            unset($row['link']);
        } else {
            $row['link'] = $href;
        }

        return $row;
    }
}
