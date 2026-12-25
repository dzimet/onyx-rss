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

use function array_is_list;
use function stripos;
use function strtolower;

/**
 * Shared SAX plumbing: container vs. leaf tracking, character data
 * accumulation, attribute capture, repeated-element promotion to lists and
 * cross-format normalization helpers.
 *
 * @internal
 */
abstract class AbstractHandler implements HandlerInterface
{
    protected string $scope = '';

    protected int $itemIndex = -1;

    /**
     * @var array<string, mixed>
     */
    protected array $data = ['channel' => [], 'items' => []];

    /**
     * @var array<string, string>
     */
    protected array $namespaces = [];

    protected bool $inLeaf = false;

    protected string $leafTag = '';

    protected string $leafText = '';

    /**
     * @var array<string, string>
     */
    protected array $leafAttrs = [];

    abstract protected function isContainer(string $lowerTag): bool;

    /**
     * @param array<string, string> $attrs
     */
    abstract protected function enterContainer(string $lowerTag, array $attrs): void;

    abstract protected function leaveContainer(string $lowerTag): void;

    final public function tagOpen(string $tag, array $attrs): void
    {
        foreach ($attrs as $name => $value) {
            if (stripos($name, 'xmlns') !== false) {
                $this->namespaces[$name] = $value;
            }
        }

        $lower = strtolower($tag);

        if ($this->isContainer($lower)) {
            $this->abandonLeaf();
            $this->enterContainer($lower, $attrs);

            return;
        }

        $this->inLeaf = true;
        $this->leafTag = $tag;
        $this->leafText = '';
        $this->leafAttrs = $attrs;
    }

    final public function tagClose(string $tag): void
    {
        $lower = strtolower($tag);

        if ($this->inLeaf && $lower === strtolower($this->leafTag)) {
            $this->commitLeaf();

            return;
        }

        $this->leaveContainer($lower);
    }

    final public function cdata(string $data): void
    {
        if ($this->inLeaf) {
            $this->leafText .= $data;
        }
    }

    protected function commitLeaf(): void
    {
        $value = $this->leafText;

        if ($this->leafAttrs !== []) {
            $value = $value === ''
                ? ['@attributes' => $this->leafAttrs]
                : ['value' => $value, '@attributes' => $this->leafAttrs];
        }

        $this->store($this->leafTag, $value);
        $this->abandonLeaf();
    }

    protected function abandonLeaf(): void
    {
        $this->inLeaf = false;
        $this->leafTag = '';
        $this->leafText = '';
        $this->leafAttrs = [];
    }

    protected function store(string $key, mixed $value): void
    {
        if ($this->scope === 'item') {
            if ($this->itemIndex < 0) {
                return;
            }

            $ref = &$this->data['items'][$this->itemIndex];
        } else {
            $section = match ($this->scope) {
                'image', 'textinput' => $this->scope,
                default => 'channel',
            };

            if (!isset($this->data[$section]) || !is_array($this->data[$section])) {
                $this->data[$section] = [];
            }

            $ref = &$this->data[$section];
        }

        if (!array_key_exists($key, $ref)) {
            $ref[$key] = $value;
        } elseif (is_array($ref[$key]) && array_is_list($ref[$key])) {
            $ref[$key][] = $value;
        } else {
            $ref[$key] = [$ref[$key], $value];
        }

        unset($ref);
    }

    protected function scopeHas(string $key): bool
    {
        if ($this->scope === 'item') {
            return $this->itemIndex >= 0 && array_key_exists($key, $this->data['items'][$this->itemIndex]);
        }

        $section = match ($this->scope) {
            'image', 'textinput' => $this->scope,
            default => 'channel',
        };

        return isset($this->data[$section][$key]);
    }

    /**
     * Like store(), but the first occurrence is already wrapped in a list.
     */
    protected function storeList(string $key, mixed $value): void
    {
        $this->store($key, $this->scopeHas($key) ? $value : [$value]);
    }

    /**
     * Plain text of a stored value: string leaves as-is, leaves with
     * attributes via their 'value', lists via their first entry.
     */
    protected function textOf(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            if (array_key_exists('value', $value)) {
                return (string) $value['value'];
            }

            if ($value !== [] && array_is_list($value)) {
                return $this->textOf($value[0]);
            }
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    protected function asList(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [$value];
    }

    /**
     * @return list<string>
     */
    protected function textList(mixed $value): array
    {
        $out = [];

        foreach ($this->asList($value) as $entry) {
            $text = $this->textOf($entry);

            if ($text !== null) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Common cross-format item keys, filled only when derivable and absent.
     *
     * @param array<string, mixed> $item
     */
    protected function normalizeItem(array &$item): void
    {
        if (!isset($item['author']) && isset($item['dc:creator'])) {
            $item['author'] = $this->textOf($item['dc:creator']) ?? '';
        }

        if (!isset($item['description']) && isset($item['content:encoded'])) {
            $item['description'] = $this->textOf($item['content:encoded']) ?? '';
        }

        if (!isset($item['date'])) {
            foreach (['pubDate', 'dc:date'] as $key) {
                if (isset($item[$key])) {
                    $text = $this->textOf($item[$key]);

                    if ($text !== null) {
                        $item['date'] = $text;
                        break;
                    }
                }
            }
        }

        if (isset($item['guid']) && !isset($item['id'])) {
            $item['id'] = $this->textOf($item['guid']) ?? '';
        }

        if (isset($item['category']) && !isset($item['categories'])) {
            $item['categories'] = $this->textList($item['category']);
        }
    }

    protected function attachNamespaces(): void
    {
        if ($this->namespaces !== []) {
            $this->data['namespaces'] = $this->namespaces;
        }
    }
}
