<?php

declare(strict_types=1);

/*
 * This file is part of the onyx-rss package.
 *
 * Modernized port of the ONYX RSS parser (v1.3) by Edward R. Swindelles,
 * originally published at http://www.readinged.com/onyx/rss/ (now defunct).
 *
 * Copyright (c) 2003 Edward R. Swindelles
 * Copyright (c) 2026 dzimet
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Onyx\Rss;

use InvalidArgumentException;
use Onyx\Rss\Exception\CacheException;
use Onyx\Rss\Exception\FetchException;
use Onyx\Rss\Exception\InvalidItemException;
use Onyx\Rss\Exception\ParseException;
use RuntimeException;

/**
 * Lightweight, SAX-based parser for RSS 0.9x and 2.0 feeds.
 *
 * Feeds are fetched over HTTP(S) with cURL or read from the local filesystem,
 * parsed into channel metadata, items, image, textinput and namespace data,
 * and optionally cached to disk as a single JSON file.
 *
 * Errors are reported by throwing exceptions implementing
 * {@see \Onyx\Rss\Exception\ExceptionInterface}.
 */
final class Parser
{
    public const VERSION = '2.0.0';

    /** Channel (feed) metadata. */
    public const DATA_META = 'meta';

    /** Feed items as a list of associative arrays. */
    public const DATA_ITEMS = 'items';

    /** Channel image, if present. */
    public const DATA_IMAGE = 'image';

    /** Channel textinput, if present. */
    public const DATA_TEXT_INPUT = 'textinput';

    /** XML namespace declarations found while parsing. */
    public const DATA_NAMESPACES = 'namespaces';

    /** Age of the cache used for the last parse, in minutes. */
    public const DATA_CACHE_AGE = 'cache_age';

    /** Return data as associative arrays (default). */
    public const FETCH_ASSOC = 1;

    /** Return data as objects. */
    public const FETCH_OBJECT = 2;

    /** Default cache expiry, in minutes. */
    public const DEFAULT_EXPIRY_MINUTES = 180;

    private const HTTP_TIMEOUT_SECONDS = 30;
    private const HTTP_CONNECT_TIMEOUT_SECONDS = 10;
    private const MAX_REDIRECTS = 5;

    private ?\XMLParser $parser = null;

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    private string $rawData = '';

    private string $cachePath;

    private int $expiryMinutes = self::DEFAULT_EXPIRY_MINUTES;

    private int $cacheAge = 0;

    private int $fetchMode = self::FETCH_ASSOC;

    private string $currentTag = '';

    private string $section = '';

    private int $itemIndex = 0;

    private int $outputIndex = -1;

    private bool $insideTag = true;

    public function __construct(
        private readonly ?string $sourceEncoding = null,
        private readonly ?string $targetEncoding = null,
    ) {
        $this->cachePath = sys_get_temp_dir();
    }

    /**
     * Fetch, parse and (optionally) cache a feed.
     *
     * @param string   $uri           HTTP(S) URL or local path of the feed.
     * @param string|null $cache      Cache file name (basename only); null disables caching.
     * @param int|null $expiryMinutes Cache lifetime in minutes; null uses the default.
     *
     * @throws FetchException     If the feed could not be fetched.
     * @throws ParseException     If the feed is not well-formed XML.
     * @throws CacheException     If a cache file could not be read or written.
     * @throws InvalidArgumentException If an encoding is not supported.
     */
    public function parse(string $uri, ?string $cache = null, ?int $expiryMinutes = null): void
    {
        $this->initParser();
        $this->resetVars();

        $cacheFile = $cache !== null
            ? rtrim($this->cachePath, '/\\') . DIRECTORY_SEPARATOR . basename($cache)
            : null;

        if (
            $cacheFile === null
            || !is_readable($cacheFile)
            || $this->cacheNeedsUpdating($uri, $cacheFile, $expiryMinutes)
        ) {
            $this->rawData = $this->fetch($uri);

            if (!xml_parse($this->parser, $this->rawData, true)) {
                throw new ParseException(sprintf(
                    'XML error in "%s": %s (at line %d)',
                    $uri,
                    xml_error_string(xml_get_error_code($this->parser)),
                    xml_get_current_line_number($this->parser)
                ));
            }

            $this->cacheAge = 0;

            if ($cacheFile !== null) {
                $this->writeCache($cacheFile);
            }
        } else {
            $this->readCache($cacheFile);
        }
    }

    /**
     * Return parsed data of the requested type.
     *
     * @param string $type One of the DATA_* constants.
     *
     * @return mixed Array/object for the requested section, the cache age in
     *               minutes for DATA_CACHE_AGE, or null when not available.
     */
    public function getData(string $type): mixed
    {
        return match ($type) {
            self::DATA_META => $this->section('channel'),
            self::DATA_IMAGE => $this->section('image'),
            self::DATA_TEXT_INPUT => $this->section('textinput'),
            self::DATA_NAMESPACES => $this->section('namespaces'),
            self::DATA_ITEMS => $this->items(),
            self::DATA_CACHE_AGE => $this->cacheAge,
            default => null,
        };
    }

    /**
     * Return the raw, unparsed feed content from the last parse.
     */
    public function getRawData(): string
    {
        return $this->rawData;
    }

    public function numItems(): int
    {
        return isset($this->data['items']) ? count($this->data['items']) : 0;
    }

    /**
     * Return the next item, or null when exhausted or past $max items.
     */
    public function getNextItem(?int $max = null): array|object|null
    {
        $this->outputIndex++;

        if (($max !== null && $this->outputIndex >= $max) || !isset($this->data['items'][$this->outputIndex])) {
            return null;
        }

        return $this->convertItem($this->data['items'][$this->outputIndex]);
    }

    /**
     * Return the item at $index.
     *
     * @throws InvalidItemException If no item exists at that index.
     */
    public function itemAt(int $index): array|object
    {
        if (!isset($this->data['items'][$index])) {
            throw new InvalidItemException(sprintf('No item exists at index %d.', $index));
        }

        return $this->convertItem($this->data['items'][$index]);
    }

    /**
     * Directory in which cache files are stored. Defaults to sys_get_temp_dir().
     */
    public function setCachePath(string $path): self
    {
        $this->cachePath = $path;

        return $this;
    }

    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    /**
     * Default cache lifetime, in minutes.
     */
    public function setExpiryTime(int $minutes): self
    {
        $this->expiryMinutes = $minutes;

        return $this;
    }

    public function getExpiryTime(): int
    {
        return $this->expiryMinutes;
    }

    /**
     * @param int $mode FETCH_ASSOC or FETCH_OBJECT.
     *
     * @throws InvalidArgumentException On any other value.
     */
    public function setFetchMode(int $mode): self
    {
        if (!in_array($mode, [self::FETCH_ASSOC, self::FETCH_OBJECT], true)) {
            throw new InvalidArgumentException(sprintf('Invalid fetch mode "%d".', $mode));
        }

        $this->fetchMode = $mode;

        return $this;
    }

    public function getFetchMode(): int
    {
        return $this->fetchMode;
    }

    /**
     * Age of the cache used by the most recent parse, in minutes.
     */
    public function cacheAge(): int
    {
        return $this->cacheAge;
    }

    private function tagOpen(\XMLParser $parser, string $tag, array $attrs): void
    {
        $this->insideTag = false;
        $this->currentTag = $tag;
        $lowerTag = strtolower($tag);

        switch ($lowerTag) {
            case 'channel':
                $this->section = 'channel';
                break;
            case 'item':
                if ($this->section === 'channel' || $this->section === '') {
                    $this->itemIndex++;
                    $this->section = 'item';
                }
                break;
            case 'image':
            case 'textinput':
                if ($this->section === 'channel' || $this->section === '') {
                    $this->section = $lowerTag;
                }
                break;
        }

        foreach ($attrs as $name => $value) {
            if (stripos($name, 'xmlns') !== false) {
                $this->data['namespaces'][$name] = $value;
            }
        }
    }

    private function tagClose(\XMLParser $parser, string $tag): void
    {
        $this->insideTag = true;
        $lowerTag = strtolower($tag);

        switch ($lowerTag) {
            case 'channel':
                if ($this->section === 'channel') {
                    $this->section = '';
                }
                break;
            case 'item':
            case 'image':
            case 'textinput':
                if ($this->section === $lowerTag) {
                    $this->section = 'channel';
                }
                break;
        }
    }

    private function cdata(\XMLParser $parser, string $data): void
    {
        if ($this->insideTag || $this->section === '') {
            return;
        }

        if ($this->section === 'item') {
            $index = $this->itemIndex - 1;

            if (!isset($this->data['items'][$index][$this->currentTag])) {
                $this->data['items'][$index][$this->currentTag] = $data;
            } else {
                $this->data['items'][$index][$this->currentTag] .= $data;
            }

            return;
        }

        if (!isset($this->data[$this->section][$this->currentTag])) {
            $this->data[$this->section][$this->currentTag] = $data;
        } else {
            $this->data[$this->section][$this->currentTag] .= $data;
        }
    }

    private function initParser(): void
    {
        if (!function_exists('xml_parser_create')) {
            throw new RuntimeException('PHP\'s XML extension is not available.');
        }

        if ($this->parser !== null) {
            xml_parser_free($this->parser);
            $this->parser = null;
        }

        if ($this->sourceEncoding !== null) {
            try {
                $parser = @xml_parser_create($this->sourceEncoding);
            } catch (\ValueError $exception) {
                throw new InvalidArgumentException(
                    sprintf('Unsupported source encoding "%s".', $this->sourceEncoding),
                    0,
                    $exception
                );
            }

            if ($parser === false) {
                throw new InvalidArgumentException(
                    sprintf('Unsupported source encoding "%s".', $this->sourceEncoding)
                );
            }
        } else {
            $parser = xml_parser_create();
        }

        if ($this->targetEncoding !== null) {
            try {
                $targetEncodingAccepted = @xml_parser_set_option(
                    $parser,
                    XML_OPTION_TARGET_ENCODING,
                    $this->targetEncoding
                );
            } catch (\ValueError $exception) {
                xml_parser_free($parser);

                throw new InvalidArgumentException(
                    sprintf('Unsupported target encoding "%s".', $this->targetEncoding),
                    0,
                    $exception
                );
            }

            if (!$targetEncodingAccepted) {
                xml_parser_free($parser);

                throw new InvalidArgumentException(
                    sprintf('Unsupported target encoding "%s".', $this->targetEncoding)
                );
            }
        }

        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        xml_set_element_handler(
            $parser,
            function (\XMLParser $parser, string $tag, array $attrs): void {
                $this->tagOpen($parser, $tag, $attrs);
            },
            function (\XMLParser $parser, string $tag): void {
                $this->tagClose($parser, $tag);
            }
        );
        xml_set_character_data_handler(
            $parser,
            function (\XMLParser $parser, string $data): void {
                $this->cdata($parser, $data);
            }
        );

        $this->parser = $parser;
    }

    private function resetVars(): void
    {
        $this->rawData = '';
        $this->data = [];
        $this->cacheAge = 0;
        $this->currentTag = '';
        $this->section = '';
        $this->itemIndex = 0;
        $this->outputIndex = -1;
        $this->insideTag = true;
    }

    /**
     * Fetch feed contents via cURL (http/https) or the filesystem.
     */
    private function fetch(string $uri): string
    {
        if ($this->isRemote($uri)) {
            return $this->httpRequest($uri, false);
        }

        $data = @file_get_contents($uri);

        if ($data === false) {
            throw new FetchException(sprintf('Could not read "%s". Check the path and permissions.', $uri));
        }

        return $data;
    }

    /**
     * Perform an HTTP(S) request. When $headOnly is true the response body is
     * discarded and the raw response headers are returned instead.
     */
    private function httpRequest(string $uri, bool $headOnly): string
    {
        $ch = curl_init($uri);

        if ($ch === false) {
            throw new FetchException(sprintf('Could not initialize cURL for "%s".', $uri));
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => self::MAX_REDIRECTS,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADER => $headOnly,
            CURLOPT_NOBODY => $headOnly,
            CURLOPT_USERAGENT => 'onyx-rss/' . self::VERSION,
        ]);

        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($result)) {
            throw new FetchException(sprintf('Could not fetch "%s": %s', $uri, $error));
        }

        if (!$headOnly && $status >= 400) {
            throw new FetchException(sprintf('Fetching "%s" failed with HTTP status %d.', $uri, $status));
        }

        return $result;
    }

    /**
     * Last-Modified timestamp of a remote URI, or 0 when unavailable.
     */
    private function remoteModTime(string $uri): int
    {
        try {
            $headers = $this->httpRequest($uri, true);
        } catch (FetchException) {
            return 0;
        }

        $modTime = 0;

        foreach (preg_split('/\r\n|\r|\n/', $headers) as $line) {
            if (stripos($line, 'last-modified:') === 0) {
                $timestamp = strtotime(trim(substr($line, 14)));

                if ($timestamp !== false) {
                    $modTime = $timestamp;
                }
            }
        }

        return $modTime;
    }

    private function isRemote(string $uri): bool
    {
        return preg_match('#^https?://#i', $uri) === 1;
    }

    private function cacheNeedsUpdating(string $uri, string $cacheFile, ?int $expiryMinutes): bool
    {
        $cacheMod = (int) @filemtime($cacheFile);
        $uriMod = $this->isRemote($uri)
            ? $this->remoteModTime($uri)
            : (int) (@filemtime($uri) ?: 0);

        $expiry = $expiryMinutes ?? $this->expiryMinutes;

        return (int) ceil((time() - $cacheMod) / 60) >= $expiry || $uriMod >= $cacheMod;
    }

    private function readCache(string $cacheFile): void
    {
        $json = @file_get_contents($cacheFile);

        if ($json === false) {
            throw new CacheException(sprintf('Unable to read cache file "%s".', $cacheFile));
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new CacheException(
                sprintf('Cache file "%s" is not valid JSON.', $cacheFile),
                0,
                $exception
            );
        }

        if (
            !is_array($payload)
            || !array_key_exists('data', $payload)
            || !is_array($payload['data'])
            || !array_key_exists('raw', $payload)
            || !is_string($payload['raw'])
        ) {
            throw new CacheException(sprintf('Cache file "%s" has an unexpected format.', $cacheFile));
        }

        $this->data = $payload['data'];
        $this->rawData = $payload['raw'];
        $this->cacheAge = (int) ceil((time() - (int) filemtime($cacheFile)) / 60);
    }

    /**
     * Write the cache atomically: payload goes to a temporary file which is
     * then renamed over the target.
     */
    private function writeCache(string $cacheFile): void
    {
        $payload = json_encode(
            ['data' => $this->data, 'raw' => $this->rawData],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        $tempFile = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tempFile, $payload) === false) {
            throw new CacheException(sprintf(
                'Unable to write cache file "%s". Check that the cache directory exists and is writeable.',
                $cacheFile
            ));
        }

        if (!rename($tempFile, $cacheFile)) {
            @unlink($tempFile);

            throw new CacheException(sprintf('Unable to move cache file into place at "%s".', $cacheFile));
        }

        $this->cacheAge = 0;
    }

    private function section(string $name): array|object|null
    {
        if (!isset($this->data[$name])) {
            return null;
        }

        return $this->fetchMode === self::FETCH_ASSOC ? $this->data[$name] : (object) $this->data[$name];
    }

    private function items(): array|object|null
    {
        if (!isset($this->data['items'])) {
            return null;
        }

        if ($this->fetchMode === self::FETCH_ASSOC) {
            return $this->data['items'];
        }

        return array_map(
            static fn (array $item): object => (object) $item,
            $this->data['items']
        );
    }

    private function convertItem(array $item): array|object
    {
        return $this->fetchMode === self::FETCH_ASSOC ? $item : (object) $item;
    }
}
